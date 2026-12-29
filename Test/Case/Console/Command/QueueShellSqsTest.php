<?php

App::uses('QueueShell', 'Queue.Console/Command');
App::uses('CakeTestCase', 'TestSuite');
App::uses('ConnectionManager', 'Model');

/**
 * runworkersqs loop: a job that errors, has no task, or leaks a transaction
 * must be marked failed without stopping the worker or affecting later jobs.
 */
class QueueShellSqsTest extends CakeTestCase {

	public $Shell;

	public $QueuedTask;

	public function setUp() {
		parent::setUp();
		Configure::write('Queue', [
			'sleeptime' => 0,
			'gcprob' => 0,
			'workermaxruntime' => 0,
			'exitwhennothingtodo' => true,
			'pidfilepath' => TMP . 'queue' . DS,
			'log' => false,
		]);

		$this->QueuedTask = new SqsQueuedTaskStub();
		$this->Shell = new SqsTestQueueShell();
		$this->Shell->QueuedTask = $this->QueuedTask;
		$this->Shell->args = ['https://sqs.test/queue'];
		$this->Shell->params = [];
	}

	public function testUnknownJobTypeIsMarkedFailedAndLoopContinues() {
		$this->Shell->addTestTask('QueueSqsSucceeds', new SqsSucceedsTask());
		$this->QueuedTask->jobs = [
			$this->_job(1, 'NoSuchJob'),
			$this->_job(2, 'SqsSucceeds'),
		];

		$this->Shell->runworkersqs();

		$this->assertSame([1 => 'RuntimeException: No QueueNoSuchJobTask found for job type "NoSuchJob"'], $this->QueuedTask->failed);
		$this->assertSame([2], $this->QueuedTask->done);
	}

	public function testPhpErrorIsMarkedFailedAndLoopContinues() {
		$this->Shell->addTestTask('QueueSqsThrowsError', new SqsThrowsErrorTask());
		$this->Shell->addTestTask('QueueSqsSucceeds', new SqsSucceedsTask());
		$this->QueuedTask->jobs = [
			$this->_job(1, 'SqsThrowsError'),
			$this->_job(2, 'SqsSucceeds'),
		];

		$this->Shell->runworkersqs();

		$this->assertSame([1], array_keys($this->QueuedTask->failed));
		$this->assertStringStartsWith('Error: Call to a member function run() on null', $this->QueuedTask->failed[1]);
		$this->assertSame([2], $this->QueuedTask->done);
	}

	public function testStaleFailureMessageDoesNotLabelLaterJob() {
		$task = new SqsFailsThenThrowsTask();
		$this->Shell->addTestTask('QueueSqsFailsThenThrows', $task);
		$this->QueuedTask->jobs = [
			$this->_job(1, 'SqsFailsThenThrows'),
			$this->_job(2, 'SqsFailsThenThrows'),
		];

		$this->Shell->runworkersqs();

		$this->assertSame('invalid payload', $this->QueuedTask->failed[1]);
		$this->assertStringStartsWith('RuntimeException: boom', $this->QueuedTask->failed[2]);
	}

	public function testLeakedTransactionIsRolledBackBeforeNextJob() {
		$db = $this->_testDataSource();
		$leaksAndThrows = new SqsTransactionTask($db, 'throw');
		$leaksAndReturns = new SqsTransactionTask($db, 'return');
		$commits = new SqsTransactionTask($db, 'commit');
		$this->Shell->addTestTask('QueueSqsLeaksAndThrows', $leaksAndThrows);
		$this->Shell->addTestTask('QueueSqsLeaksAndReturns', $leaksAndReturns);
		$this->Shell->addTestTask('QueueSqsCommits', $commits);
		$this->QueuedTask->jobs = [
			$this->_job(1, 'SqsLeaksAndThrows'),
			$this->_job(2, 'SqsCommits'),
			$this->_job(3, 'SqsLeaksAndReturns'),
			$this->_job(4, 'SqsCommits'),
		];

		$this->Shell->runworkersqs();

		$this->assertFalse($db->getConnection()->inTransaction());
		$this->assertStringStartsWith('Error: ', $this->QueuedTask->failed[1]);
		$this->assertSame(
			'QueueSqsLeaksAndReturns left a database transaction open (job 3); rolled back',
			$this->QueuedTask->failed[3]
		);
		$this->assertSame([2, 4], $this->QueuedTask->done);
		//a well-behaved job after a leak runs outside any transaction and really commits
		$this->assertSame([false, false], $commits->wasInTransactionBefore);
	}

	protected function _job($id, $jobtype) {
		return ['id' => $id, 'jobtype' => $jobtype, 'data' => null, 'sqsReceiptHandle' => 'rh-' . $id];
	}

	protected function _testDataSource() {
		try {
			$db = ConnectionManager::getDataSource('test');
			$connection = $db->getConnection();
		} catch (Exception $e) {
			$connection = null;
		}
		if (!($connection instanceof PDO)) {
			$this->markTestSkipped('The test datasource is not available.');
		}
		return $db;
	}

}

class SqsTestQueueShell extends QueueShell {

	public $out = [];

	public function addTestTask($name, $task) {
		$this->_taskMap[$name] = ['class' => $name, 'settings' => []];
		$this->taskNames[] = $name;
		$this->{$name} = $task;
	}

	public function out($message = null, $newlines = 1, $level = Shell::NORMAL) {
		$this->out[] = $message;
	}

	public function hr($newlines = 0, $width = 63) {
	}

}

class SqsQueuedTaskStub {

	public $exit = false;

	public $jobs = [];

	public $done = [];

	public $failed = [];

	public function requestSqsJob($queueUrl) {
		return $this->jobs ? array_shift($this->jobs) : [];
	}

	public function markJobDoneSqs($data, $queueUrl) {
		$this->done[] = $data['id'];
	}

	public function markJobFailedSqs($data, $queueUrl, $failureMessage = null) {
		$this->failed[$data['id']] = $failureMessage;
	}

	public function cleanOldJobs() {
	}

	public function key() {
		return 'test-worker';
	}

}

class SqsSucceedsTask {

	public $autoUnserialize = false;

	public function run($data, $id = null) {
		return true;
	}

}

class SqsThrowsErrorTask {

	public $autoUnserialize = false;

	public function run($data, $id = null) {
		$missing = null;
		return $missing->run();
	}

}

class SqsFailsThenThrowsTask {

	public $autoUnserialize = false;

	public $failureMessage = '';

	protected $_calls = 0;

	public function run($data, $id = null) {
		if (++$this->_calls === 1) {
			$this->failureMessage = 'invalid payload';
			return false;
		}
		throw new RuntimeException('boom');
	}

}

class SqsTransactionTask {

	public $autoUnserialize = false;

	public $wasInTransactionBefore = [];

	protected $_db;

	protected $_mode;

	public function __construct($db, $mode) {
		$this->_db = $db;
		$this->_mode = $mode;
	}

	public function run($data, $id = null) {
		$this->wasInTransactionBefore[] = $this->_db->getConnection()->inTransaction();
		$this->_db->begin();
		if ($this->_mode === 'throw') {
			$missing = null;
			$missing->run();
		}
		if ($this->_mode === 'commit') {
			$this->_db->commit();
		}
		return true;
	}

}
