<?php

namespace Miraheze\MirahezeRequests\Jobs;

use MediaWiki\Config\Config;
use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\Notifications\Model\Event;
use MediaWiki\JobQueue\Job;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\User\User;
use MediaWiki\User\UserFactory;
use MessageLocalizer;
use Miraheze\MirahezeRequests\ConfigNames;
use Miraheze\MirahezeRequests\MirahezeRequestsStatus;
use Miraheze\MirahezeRequests\Requests\WikiDeletionRequestManager;

class WikiDeletionNotifyJob extends Job
	implements MirahezeRequestsStatus {

	public const string JOB_NAME = 'WikiDeletionNotifyJob';

	private readonly MessageLocalizer $messageLocalizer;

	private readonly int $requestID;
	private readonly string $jobError;
	private readonly string $username;
	private readonly string $status;

	public function __construct(
		array $params,
		private readonly ExtensionRegistry $extensionRegistry,
		private readonly Config $config,
		private readonly WikiDeletionRequestManager $requestManager,
		private readonly UserFactory $userFactory
	) {
		parent::__construct( self::JOB_NAME, $params );

		$this->requestID = $params['requestid'];
		$this->status = $params['status'];
		$this->jobError = $params['joberror'];
		$this->username = $params['username'];

		$this->messageLocalizer = RequestContext::getMain();
	}

	/** @inheritDoc */
	public function run(): true {
		$this->requestManager->getById( $this->requestID );

		if ( $this->status === self::STATUS_COMPLETE ) {
			$this->notifyComplete();
		}

		if ( $this->status === self::STATUS_FAILED ) {
			$this->notifyFailed();
		}

		if ( $this->status === self::STATUS_INPROGRESS ) {
			$this->notifyStarted();
		}

		return true;
	}

	private function notifyComplete(): void {
		if ( $this->requestManager->getStatus() === self::STATUS_COMPLETE ) {
			// Don't renotify for a job that is already completed.
			return;
		}

		$commentUser = User::newSystemUser( 'WikiDeletion Status Update' );
		$statusMessage = $this->messageLocalizer->msg( 'wikideletion-label-' . self::STATUS_COMPLETE )
			->inContentLanguage()
			->text();

		$comment = $this->messageLocalizer->msg( 'wikideletion-status-updated', mb_strtolower( $statusMessage ) )
			->inContentLanguage()
			->escaped();

		$this->requestManager->setStatus( self::STATUS_COMPLETE );
		$this->requestManager->addComment( $comment, $commentUser );

		if ( $this->extensionRegistry->isLoaded( 'Echo' ) ) {
			$this->requestManager->sendNotification( $comment, 'wikideletion-request-status-update', $commentUser );
		}
	}

	private function notifyFailed(): void {
		$this->requestManager->setStatus( self::STATUS_FAILED );

		$commentUser = User::newSystemUser( 'WikiDeletion Status Update' );
		$comment = $this->messageLocalizer->msg( 'wikideletion-wikideletion-failed-comment', $this->jobError )
			->inContentLanguage()
			->escaped();

		$this->requestManager->addComment( $comment, $commentUser );

		if ( !$this->extensionRegistry->isLoaded( 'Echo' ) ) {
			return;
		}

		$this->requestManager->sendNotification( $comment, 'wikideletion-request-status-update', $commentUser );

		$notifiedUsers = array_filter(
			array_map(
				fn ( string $userName ): ?User => $this->userFactory->newFromName( $userName ),
				$this->config->get( ConfigNames::WikiDeletionUsersNotifiedOnFailedRequests )
			)
		);

		$requestLink = SpecialPage::getTitleFor(
			'RequestWikiDeletionQueue', (string)$this->requestID
		)->getFullURL();

		foreach ( $notifiedUsers as $receiver ) {
			if ( !$receiver->isAllowed( 'handle-wikideletion-requests' ) ) {
				continue;
			}

			Event::create( [
				'type' => 'wikideletion-wikideletion-failed',
				'extra' => [
					'request-id' => $this->requestID,
					'request-url' => $requestLink,
					'reason' => $this->jobError,
					'notifyAgent' => true,
				],
				'agent' => $receiver,
			] );
		}
	}

	private function notifyStarted(): void {
		$user = $this->userFactory->newFromName( $this->username );
		if ( !( $user instanceof User ) ) {
			$this->setLastError( '$user is not an instance of User' );
			return;
		}

		$this->requestManager->setStatus( self::STATUS_INPROGRESS );
		$this->requestManager->logStarted( $user );

		$statusMessage = $this->messageLocalizer->msg( 'wikideletion-label-' . self::STATUS_INPROGRESS )
			->inContentLanguage()
			->text();

		$comment = $this->messageLocalizer->msg( 'wikideletion-status-updated', mb_strtolower( $statusMessage ) )
			->inContentLanguage()
			->escaped();

		$this->requestManager->addComment( $comment, $user );

		if ( $this->extensionRegistry->isLoaded( 'Echo' ) ) {
			$this->requestManager->sendNotification( $comment, 'wikideletion-request-status-update', $user );
		}
	}

	public function allowRetries(): false {
		return false;
	}
}
