<?php

namespace Miraheze\MirahezeRequests\Requests;

use MediaWiki\Extension\Notifications\Model\Event;
use MediaWiki\JobQueue\JobQueueGroupFactory;
use MediaWiki\JobQueue\JobSpecification;
use MediaWiki\Linker\LinkRenderer;
use MediaWiki\Logging\ManualLogEntry;
use MediaWiki\Message\Message;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\User\ActorStoreFactory;
use MediaWiki\User\User;
use MediaWiki\User\UserFactory;
use MediaWiki\User\UserGroupManagerFactory;
use MessageLocalizer;
use Miraheze\MirahezeRequests\Jobs\WikiDeletionJob;
use Miraheze\MirahezeRequests\Services\MirahezeRequestsDatabaseService;
use Miraheze\ManageWiki\Helpers\Factories\ModuleFactory;
use Wikimedia\Rdbms\Platform\ISQLPlatform;
use Wikimedia\Rdbms\SelectQueryBuilder;

class WikiDeletionRequestManager extends RequestManager {

	private const SYSTEM_USERS = [
		'WikiDeletion Extension',
		'WikiDeletion Status Update',
	];

	public function __construct(
		private readonly ActorStoreFactory $actorStoreFactory,
		private readonly ExtensionRegistry $extensionRegistry,
		private readonly JobQueueGroupFactory $jobQueueGroupFactory,
		private readonly LinkRenderer $linkRenderer,
		private readonly MessageLocalizer $messageLocalizer,
		private readonly MirahezeRequestsDatabaseService $dbService,
		private readonly UserFactory $userFactory,
		private readonly UserGroupManagerFactory $userGroupManagerFactory,
		private readonly ?ModuleFactory $moduleFactory,
	) {
		parent::__construct(
			'wikideletion',
			$this->dbService,
			$this->userFactory,
		);
	}

	/** @return string[] */
	public function getUserGroupsFromTarget(): array {
		$userName = $this->getRequester()->getName();
		$remoteUser = $this->actorStoreFactory
			->getUserIdentityLookup( $this->getWiki() )
			->getUserIdentityByName( $userName );

		if ( !$remoteUser ) {
			return [ $this->messageLocalizer->msg( 'wikideletion-usergroups-none' )->text() ];
		}

		return $this->userGroupManagerFactory
			->getUserGroupManager( $this->getWiki() )
			->getUserGroups( $remoteUser );
	}

	public function addComment( string $comment, User $user ): void {
		$dbw = $this->dbService->getDbw();
		$dbw->newInsertQueryBuilder()
			->insertInto( 'wikideletion_request_comments' )
			->row( [
				'request_id' => $this->getId(),
				'request_comment_text' => $comment,
				'request_comment_timestamp' => $dbw->timestamp(),
				'request_comment_actor' => $user->getActorId(),
			] )
			->caller( __METHOD__ )
			->execute();

		if (
			$this->extensionRegistry->isLoaded( 'Echo' ) &&
			!in_array( $user->getName(), self::SYSTEM_USERS, true )
		) {
			$this->sendNotification( $comment, 'wikideletion-request-comment', $user );
		}
	}

	public function getComments(): array {
		$dbw = $this->dbService->getDbw();
		$res = $dbw->newSelectQueryBuilder()
			->select( ISQLPlatform::ALL_ROWS )
			->from( 'wikideletion_request_comments' )
			->where( [ 'request_id' => $this->getId() ] )
			->orderBy( 'request_comment_timestamp', SelectQueryBuilder::SORT_ASC )
			->caller( __METHOD__ )
			->fetchResultSet();

		if ( !$res->numRows() ) {
			return [];
		}

		$comments = [];
		foreach ( $res as $row ) {
			$comments[] = [
				'comment' => $row->request_comment_text,
				'timestamp' => $row->request_comment_timestamp,
				'user' => $this->userFactory->newFromActorId( $row->request_comment_actor ),
			];
		}

		return $comments;
	}

	public function getInvolvedUsers(): array {
		return array_unique(
			array_merge( array_column( $this->getComments(), 'user' ), [ $this->getRequester() ] )
		);
	}

	public function sendNotification( string $comment, string $type, User $user ): void {
		$requestLink = SpecialPage::getTitleFor( 'RequestWikiDeletionQueue', (string)$this->getId() )->getFullURL();
		$involvedUsers = array_values( array_filter(
			array_diff( $this->getInvolvedUsers(), [ $user ] )
		) );

		foreach ( $involvedUsers as $receiver ) {
			Event::create( [
				'type' => $type,
				'extra' => [
					'request-id' => $this->getId(),
					'request-url' => $requestLink,
					'comment' => $comment,
					'notifyAgent' => true,
				],
				'agent' => $receiver,
			] );
		}
	}

	public function logStatusUpdate( string $comment, string $newStatus, User $user ): void {
		$requestQueueLink = SpecialPage::getTitleValueFor( 'RequestWikiDeletionQueue', (string)$this->getId() );
		$requestLink = $this->linkRenderer->makeLink( $requestQueueLink, "#{$this->getId()}" );

		$logEntry = new ManualLogEntry( 'wikideletion', 'statusupdate' );
		$logEntry->setPerformer( $user );
		$logEntry->setTarget( $requestQueueLink );

		if ( $comment ) {
			$logEntry->setComment( $comment );
		}

		$logEntry->setParameters( [
			'4::requestLink' => Message::rawParam( $requestLink ),
			'5::requestStatus' => mb_strtolower( $this->messageLocalizer->msg(
				"wikideletion-label-$newStatus"
			)->inContentLanguage()->text() ),
		] );

		$logEntry->publish( $logEntry->insert() );
	}

	public function logStarted( User $user ): void {
		$requestQueueLink = SpecialPage::getTitleValueFor( 'RequestWikiDeletionQueue', (string)$this->getId() );
		$requestLink = $this->linkRenderer->makeLink( $requestQueueLink, "#{$this->getId()}" );

		$logEntry = new ManualLogEntry( 'wikideletion', 'started' );
		$logEntry->setPerformer( $user );
		$logEntry->setTarget( $requestQueueLink );

		$logEntry->setParameters( [
			'4::requestTarget' => $this->getWiki(),
			'5::requestLink' => Message::rawParam( $requestLink ),
		] );

		$logEntry->publish( $logEntry->insert() );
	}

	/**
	 * Actually applies the deletion/undeletion state via ManageWiki.
	 *
	 * TODO: the exact ManageWiki core-module method(s) for toggling a
	 * wiki's deleted state haven't been confirmed yet - this is a
	 * placeholder pending that. Everything else in this class is final.
	 */
	public function applyDeletionState(): bool {
		if (
			!$this->extensionRegistry->isLoaded( 'ManageWiki' ) ||
			!$this->moduleFactory ||
			!$this->moduleFactory->isEnabled( 'core' )
		) {
			return false;
		}

		$mwCore = $this->moduleFactory->core( $this->getWiki() );

		// Placeholder - method name(s) unconfirmed.
		$mwCore->deleted( $this->getAction() === 'delete' );
		$mwCore->commit();

		return true;
	}

	public function getReason() {
		return $this->row->request_reason;
	}

	public function getWiki() {
		return $this->row->request_wiki;
	}

	public function getAction() {
		return $this->row->request_action;
	}

	public function isLocked(): bool {
		return (bool)$this->row->request_locked;
	}

	public function startAtomic( string $fname ): void {
		$this->dbService->getDbw()->startAtomic( $fname );
	}

	public function endAtomic( string $fname ): void {
		$this->dbService->getDbw()->endAtomic( $fname );
	}

	public function setLocked( int $locked ): void {
		$this->update( [ 'request_locked' => $locked ] );
	}

	public function setReason( string $reason ): void {
		$this->update( [ 'request_reason' => $reason ] );
	}

	public function setWiki( string $wiki ): void {
		$this->update( [ 'request_wiki' => $wiki ] );
	}

	public function setAction( string $action ): void {
		$this->update( [ 'request_action' => $action ] );
	}

	private function update( array $set ): void {
		$this->dbService->getDbw()->newUpdateQueryBuilder()
			->update( 'wikideletion_requests' )
			->set( $set )
			->where( [ 'request_id' => $this->getId() ] )
			->caller( __METHOD__ )
			->execute();

		foreach ( $set as $column => $value ) {
			$this->row->$column = $value;
		}
	}

	public function executeJob( string $username ): void {
		$this->jobQueueGroupFactory->makeJobQueueGroup()->push(
			new JobSpecification(
				WikiDeletionJob::JOB_NAME,
				[
					'requestid' => $this->getId(),
					'username' => $username,
				]
			)
		);
	}
}
