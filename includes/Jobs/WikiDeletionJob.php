<?php

namespace Miraheze\MirahezeRequests\Jobs;

use MediaWiki\Context\RequestContext;
use MediaWiki\JobQueue\Job;
use MediaWiki\JobQueue\JobQueueGroupFactory;
use MediaWiki\JobQueue\JobSpecification;
use MessageLocalizer;
use Miraheze\MirahezeRequests\MirahezeRequestsStatus;
use Miraheze\MirahezeRequests\Requests\WikiDeletionRequestManager;

class WikiDeletionJob extends Job implements MirahezeRequestsStatus {

	public const string JOB_NAME = 'WikiDeletionJob';

	private readonly MessageLocalizer $messageLocalizer;

	private readonly int $requestID;
	private readonly string $username;

	private string $jobError;

	public function __construct(
		array $params,
		private readonly JobQueueGroupFactory $jobQueueGroupFactory,
		private readonly WikiDeletionRequestManager $requestManager,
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
			$this->jobError = $this->messageLocalizer->msg( 'wikideletion-comment-permissions' )
				->inContentLanguage()->text();
			$this->setLastError( $this->jobError );
			$this->notifyFailed();
			return true;
		}

		$this->jobQueueGroupFactory->makeJobQueueGroup()->push(
			new JobSpecification(
				WikiDeletionNotifyJob::JOB_NAME,
				[
					// No errors
					'joberror' => '',
					'requestid' => $this->requestID,
					'status' => self::STATUS_INPROGRESS,
					'username' => $this->username,
				]
			)
		);

		$applied = $this->requestManager->applyDeletionState();

		if ( !$applied ) {
			$this->jobError = $this->messageLocalizer->msg( 'wikideletion-comment-unknown-error' )
				->inContentLanguage()->text();

			$this->setLastError( $this->jobError );
			$this->notifyFailed();
			return true;
		}

		$this->jobQueueGroupFactory->makeJobQueueGroup()->push(
			new JobSpecification(
				WikiDeletionNotifyJob::JOB_NAME,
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
				WikiDeletionNotifyJob::JOB_NAME,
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
