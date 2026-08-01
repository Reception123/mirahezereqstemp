<?php

namespace Miraheze\MirahezeRequests\Requests;

use MediaWiki\Config\Config;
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
use Miraheze\MirahezeRequests\ConfigNames;
use Miraheze\MirahezeRequests\Jobs\RenameWikiJob;
use Miraheze\MirahezeRequests\Services\MirahezeRequestsDatabaseService;
use Miraheze\ManageWiki\Helpers\Factories\ModuleFactory;
use Wikimedia\Rdbms\Platform\ISQLPlatform;
use Wikimedia\Rdbms\SelectQueryBuilder;

class RenameWikiRequestManager extends RequestManager {

	private const SYSTEM_USERS = [
		'RenameWiki Extension',
		'RenameWiki Status Update',
	];

	public function __construct(
		private readonly ActorStoreFactory $actorStoreFactory,
		private readonly ExtensionRegistry $extensionRegistry,
		private readonly JobQueueGroupFactory $jobQueueGroupFactory,
		private readonly LinkRenderer $linkRenderer,
		private readonly MessageLocalizer $messageLocalizer,
		private readonly Config $config,
		private readonly MirahezeRequestsDatabaseService $dbService,
		private readonly UserFactory $userFactory,
		private readonly UserGroupManagerFactory $userGroupManagerFactory,
		private readonly ?ModuleFactory $moduleFactory,
	) {
		parent::__construct(
			'renamewiki',
			$this->dbService,
			$this->userFactory,
		);
	}

	public function addComment( string $comment, User $user ): void {
		$dbw = $this->dbService->getDbw();
		$dbw->newInsertQueryBuilder()
			->insertInto( 'renamewiki_request_comments' )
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
			$this->sendNotification( $comment, 'renamewiki-request-comment', $user );
		}
	}

	public function getComments(): array {
		$dbw = $this->dbService->getDbw();
		$res = $dbw->newSelectQueryBuilder()
			->select( ISQLPlatform::ALL_ROWS )
			->from( 'renamewiki_request_comments' )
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
		$requestLink = SpecialPage::getTitleFor( 'RequestRenameWikiQueue', (string)$this->getId() )->getFullURL();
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
		$requestQueueLink = SpecialPage::getTitleValueFor( 'RequestRenameWikiQueue', (string)$this->getId() );
		$requestLink = $this->linkRenderer->makeLink( $requestQueueLink, "#{$this->getId()}" );

		$logEntry = new ManualLogEntry(
			$this->isPrivate( forced: false ) ? 'renamewikiprivate' : 'renamewiki',
			'statusupdate'
		);

		$logEntry->setPerformer( $user );
		$logEntry->setTarget( $requestQueueLink );

		if ( $comment ) {
			$logEntry->setComment( $comment );
		}

		$logEntry->setParameters( [
			'4::requestLink' => Message::rawParam( $requestLink ),
			'5::requestStatus' => mb_strtolower( $this->messageLocalizer->msg(
				"renamewiki-label-$newStatus"
			)->inContentLanguage()->text() ),
		] );

		$logEntry->publish( $logEntry->insert() );
	}

	public function logStarted( User $user ): void {
		$requestQueueLink = SpecialPage::getTitleValueFor( 'RequestRenameWikiQueue', (string)$this->getId() );
		$requestLink = $this->linkRenderer->makeLink( $requestQueueLink, "#{$this->getId()}" );

		$logEntry = new ManualLogEntry(
			$this->isPrivate( forced: false ) ? 'renamewikiprivate' : 'renamewiki',
			'started'
		);

		$logEntry->setPerformer( $user );
		$logEntry->setTarget( $requestQueueLink );

		$logEntry->setParameters( [
			'4::requestTarget' => $this->getNewWiki(),
			'5::requestLink' => Message::rawParam( $requestLink ),
		] );

		$logEntry->publish( $logEntry->insert() );
	}

	/** @return string[] */
	public function getUserGroupsFromTarget(): array {
		// The old wiki is what matters here: the requester's authority to
		// rename a wiki is judged by their standing on the wiki being
		// renamed, not the (not yet existing) new identity.
		$userName = $this->getRequester()->getName();
		$remoteUser = $this->actorStoreFactory
			->getUserIdentityLookup( $this->getOldWiki() )
			->getUserIdentityByName( $userName );

		if ( !$remoteUser ) {
			return [ $this->messageLocalizer->msg( 'renamewiki-usergroups-none' )->text() ];
		}

		return $this->userGroupManagerFactory
			->getUserGroupManager( $this->getOldWiki() )
			->getUserGroups( $remoteUser );
	}

	public function getCommand(): string {
		$command = $this->config->get( ConfigNames::ScriptCommand );
		return str_replace(
			[ '{oldwiki}', '{newwiki}' ],
			[ $this->getOldWiki(), $this->getNewWiki() ],
			$command
		);
	}

	public function getReason() {
		return $this->row->request_reason;
	}

	public function getScope() {
		return $this->row->request_scope;
	}

	public function getStewardLink() {
		return $this->row->request_stewardlink;
	}

	public function getOldWiki() {
		return $this->row->request_oldwiki;
	}

	public function getNewWiki() {
		return $this->row->request_newwiki;
	}

	public function isLocked(): bool {
		return (bool)$this->row->request_locked;
	}

	public function isPrivate( bool $forced ): bool {
		if ( !$forced && $this->row->request_private ) {
			return true;
		}

		if (
			!$this->extensionRegistry->isLoaded( 'ManageWiki' ) ||
			!$this->moduleFactory ||
			!$this->moduleFactory->isEnabled( 'core' )
		) {
			return false;
		}

		$mwCore = $this->moduleFactory->core( $this->getNewWiki() );
		if ( !$mwCore->isEnabled( 'private-wikis' ) ) {
			return false;
		}

		return $mwCore->isPrivate();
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

	public function setPrivate( int $private ): void {
		$this->update( [ 'request_private' => $private ] );
	}

	public function setReason( string $reason ): void {
		$this->update( [ 'request_reason' => $reason ] );
	}

	public function setOldWiki( string $oldwiki ): void {
		$this->update( [ 'request_oldwiki' => $oldwiki ] );
	}

	public function setNewWiki( string $newwiki ): void {
		$this->update( [ 'request_newwiki' => $newwiki ] );
	}

	private function update( array $set ): void {
		$this->dbService->getDbw()->newUpdateQueryBuilder()
			->update( 'renamewiki_requests' )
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
				RenameWikiJob::JOB_NAME,
				[
					'requestid' => $this->getId(),
					'username' => $username,
				]
			)
		);
	}
}
