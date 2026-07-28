<?php

namespace Miraheze\MirahezeRequests\Jobs;

use MediaWiki\Context\RequestContext;
use MediaWiki\JobQueue\Job;
use MediaWiki\JobQueue\JobQueueGroupFactory;
use MediaWiki\JobQueue\JobSpecification;
use MediaWiki\Shell\Shell;
use MessageLocalizer;
use Miraheze\MirahezeRequests\MirahezeRequestsStatus;
use Miraheze\MirahezeRequests\Requests\RenameWikiRequestManager;

class RenameWikiJob extends Job implements MirahezeRequestsStatus {

	public const string JOB_NAME = 'RenameWikiJob';

	private readonly MessageLocalizer $messageLocalizer;

	private readonly int $requestID;
	private readonly string $username;

	private string $jobError;

	public function __construct(
		array $params,
		private readonly JobQueueGroupFactory $jobQueueGroupFactory,
		private readonly RenameWikiRequestManager $requestManager,
	) {
		parent::__construct( self::JOB_NAME, $params );

		$this->requestID = $params['requestid'];
		$this->username = $params['username'];

		$this->messageLocalizer = RequestContext::getMain();
		$this->executionFlags |= self::JOB_NO_EXPLICIT_TRX_ROUND;
	}

	/** @inheritDoc */
	public function run(): true {
		$this->requestManager->getById( $this->requestID );
		if ( $this->requestManager->getStatus() === self::STATUS_COMPLETE ) {
			// Don't rerun a job that is already completed.
			return true;
		}

		if ( !in_array( 'bureaucrat', $this->requestManager->getUserGroupsFromTarget(), true ) ) {
			$this->jobError = $this->messageLocalizer->msg( 'renamewiki-comment-permissions' )
				->inContentLanguage()->text();
			$this->setLastError( $this->jobError );
			$this->notifyFailed();
			return true;
		}

		$this->jobQueueGroupFactory->makeJobQueueGroup()->push(
			new JobSpecification(
				RenameWikiNotifyJob::JOB_NAME,
				[
					// No errors
					'joberror' => '',
					'requestid' => $this->requestID,
					'status' => self::STATUS_INPROGRESS,
					'username' => $this->username,
				]
			)
		);

		$command = explode( ' ', $this->requestManager->getCommand() );
		$result = Shell::command( ...$command )
			->limits( [ 'time' => 600, 'memory' => 0, 'filesize' => 0 ] )
			->execute();

		if ( $result->getExitCode() !== 0 ) {
			$this->jobError = trim( $result->getStderr() ) ?: $this->messageLocalizer->msg(
				'renamewiki-comment-unknown-error'
			)->inContentLanguage()->text();

			$this->setLastError( $this->jobError );
			$this->notifyFailed();
			return true;
		}

		$this->jobQueueGroupFactory->makeJobQueueGroup()->push(
			new JobSpecification(
				RenameWikiNotifyJob::JOB_NAME,
				[
					// No errors
					'joberror' => '',
					'requestid' => $this->requestID,
					'status' => self::STATUS_COMPLETE,
					'username' => $this->username,
				]
			)
		);

		return true;
	}

	private function notifyFailed(): void {
		$this->jobQueueGroupFactory->makeJobQueueGroup()->push(
			new JobSpecification(
				RenameWikiNotifyJob::JOB_NAME,
				[
					'joberror' => $this->jobError,
					'requestid' => $this->requestID,
					'status' => self::STATUS_FAILED,
					'username' => $this->username,
				]
			)
		);
	}

	public function allowRetries(): false {
		return false;
	}
}
