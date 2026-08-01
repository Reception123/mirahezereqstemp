<?php

namespace Miraheze\MirahezeRequests\Specials;

use MediaWiki\Exception\ErrorPageError;
use MediaWiki\Exception\PermissionsError;
use MediaWiki\Extension\Notifications\Model\Event;
use MediaWiki\Html\Html;
use MediaWiki\Logging\ManualLogEntry;
use MediaWiki\Message\Message;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\SpecialPage\FormSpecialPage;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\Status\Status;
use MediaWiki\User\User;
use MediaWiki\User\UserFactory;
use MediaWiki\WikiMap\WikiMap;
use Miraheze\MirahezeRequests\ConfigNames;
use Miraheze\MirahezeRequests\MirahezeRequestsStatus;
use Miraheze\MirahezeRequests\Services\MirahezeRequestsValidator;
use Wikimedia\Rdbms\IConnectionProvider;

class SpecialRequestWikiDeletion extends FormSpecialPage
	implements MirahezeRequestsStatus {

	public function __construct(
		private readonly IConnectionProvider $connectionProvider,
		private readonly MirahezeRequestsValidator $validator,
		private readonly ExtensionRegistry $extensionRegistry,
		private readonly UserFactory $userFactory
	) {
		parent::__construct( 'RequestWikiDeletion', 'request-wikideletion' );
	}

	/**
	 * @param ?string $par
	 * @throws ErrorPageError
	 */
	public function execute( $par ): void {
		$this->requireLogin( 'wikideletion-notloggedin' );
		$this->setParameter( $par );
		$this->setHeaders();

		$dbr = $this->connectionProvider->getReplicaDatabase( 'virtual-mirahezerequests' );
		if ( !WikiMap::isCurrentWikiDbDomain( $dbr->getDomainID() ) ) {
			throw new ErrorPageError( 'wikideletion-notcentral', 'wikideletion-notcentral-text' );
		}

		$this->checkPermissions();

		if ( $this->getConfig()->get( ConfigNames::WikiDeletionHelpUrl ) ) {
			$this->getOutput()->addHelpLink( $this->getConfig()->get( ConfigNames::WikiDeletionHelpUrl ), true );
		}

		$form = $this->getForm();
		if ( $form->show() ) {
			$this->onSuccess();
		}
	}

	/** @inheritDoc */
	protected function getFormFields(): array {
		return [
			'wiki' => [
				'type' => 'text',
				'label-message' => 'wikideletion-label-wiki',
				'help-message' => 'wikideletion-help-wiki',
				'required' => true,
				'validation-callback' => [ $this->validator, 'isValidWikiFormat' ],
			],
			'action' => [
				'type' => 'select',
				'label-message' => 'wikideletion-label-action',
				'options-messages' => [
					'wikideletion-action-delete' => 'delete',
					'wikideletion-action-undelete' => 'undelete',
				],
				'default' => 'delete',
				'required' => true,
			],
			'reason' => [
				'type' => 'textarea',
				'rows' => 6,
				'label-message' => 'wikideletion-label-reason',
				'help-message' => 'wikideletion-help-reason',
				'required' => true,
				'validation-callback' => [ $this->validator, 'isValidReason' ],
			],
		];
	}

	/**
	 * @inheritDoc
	 * @throws PermissionsError
	 */
	public function onSubmit( array $data ): Status {
		$token = $this->getRequest()->getVal( 'wpEditToken' );
		$userToken = $this->getContext()->getCsrfTokenSet();
		if ( !$userToken->matchToken( $token ) ) {
			return Status::newFatal( 'sessionfailure' );
		}

		if ( $this->getUser()->pingLimiter( 'request-wikideletion' ) ) {
			return Status::newFatal( 'actionthrottledtext' );
		}

		$dbw = $this->connectionProvider->getPrimaryDatabase( 'virtual-mirahezerequests' );
		$timestamp = $dbw->timestamp();

		$dbw->newInsertQueryBuilder()
			->insertInto( 'wikideletion_requests' )
			->ignore()
			->row( [
				'request_wiki' => $data['wiki'],
				'request_action' => $data['action'],
				'request_reason' => $data['reason'],
				'request_status' => self::STATUS_PENDING,
				'request_actor' => $this->getUser()->getActorId(),
				'request_timestamp' => $timestamp,
			] )
			->caller( __METHOD__ )
			->execute();

		$requestID = (string)$dbw->insertId();
		$requestQueueLink = SpecialPage::getTitleValueFor( 'RequestWikiDeletionQueue', $requestID );

		$requestLink = $this->getLinkRenderer()->makeLink( $requestQueueLink, "#$requestID" );

		$this->getOutput()->addHTML(
			Html::successBox(
				$this->msg( 'wikideletion-success' )->rawParams( $requestLink )->escaped()
			)
		);

		$logEntry = new ManualLogEntry( 'wikideletion', 'request' );

		$logEntry->setPerformer( $this->getUser() );
		$logEntry->setTarget( $requestQueueLink );
		$logEntry->setComment( $data['reason'] );

		$logEntry->setParameters(
			[
				'4::requestTarget' => $data['wiki'],
				'5::requestLink' => Message::rawParam( $requestLink ),
			]
		);

		$logID = $logEntry->insert( $dbw );
		$logEntry->publish( $logID );

		if (
			$this->extensionRegistry->isLoaded( 'Echo' ) &&
			$this->getConfig()->get( ConfigNames::WikiDeletionUsersNotifiedOnAllRequests )
		) {
			$this->sendNotifications(
				$data['reason'], $this->getUser()->getName(), $requestID, $data['wiki'], $data['action']
			);
		}

		return Status::newGood();
	}

	public function sendNotifications(
		string $reason,
		string $requester,
		string $requestID,
		string $wiki,
		string $action
	): void {
		$notifiedUsers = array_filter(
			array_map(
				fn ( string $userName ): ?User => $this->userFactory->newFromName( $userName ),
				$this->getConfig()->get( ConfigNames::WikiDeletionUsersNotifiedOnAllRequests )
			)
		);

		$requestLink = SpecialPage::getTitleFor( 'RequestWikiDeletionQueue', $requestID )->getFullURL();
		foreach ( $notifiedUsers as $receiver ) {
			if ( !$receiver->isAllowed( 'handle-wikideletion-requests' ) ) {
				continue;
			}

			Event::create( [
				'type' => 'wikideletion-new-request',
				'extra' => [
					'request-id' => $requestID,
					'reason' => $reason,
					'requester' => $requester,
					'wiki' => $wiki,
					'action' => $action,
					'notifyAgent' => true,
				],
				'agent' => $receiver,
			] );
		}
	}

	/** @throws ErrorPageError|PermissionsError */
	public function checkPermissions(): void {
		parent::checkPermissions();

		if ( !$this->getAuthority()->isDefinitelyAllowed( 'request-wikideletion' ) ) {
			throw new PermissionsError( 'request-wikideletion' );
		}

		$this->checkReadOnly();
	}

	/** @inheritDoc */
	protected function getDisplayFormat(): string {
		return 'codex';
	}

	/** @inheritDoc */
	protected function getGroupName(): string {
		return 'other';
	}

	/** @inheritDoc */
	public function doesWrites(): bool {
		return true;
	}
}
