<?php

namespace Miraheze\MirahezeRequests\Specials\Pager;

use MediaWiki\Context\IContextSource;
use MediaWiki\Linker\LinkRenderer;
use MediaWiki\User\UserFactory;
use Miraheze\MirahezeRequests\Services\MirahezeRequestsDatabaseService;

class WikiDeletionRequestQueuePager extends RequestQueuePager {

	private array $actorNameCache = [];
	private string $wiki;
	private string $action;

	public function __construct(
		IContextSource $context,
		MirahezeRequestsDatabaseService $dbService,
		LinkRenderer $linkRenderer,
		UserFactory $userFactory,
		string $requester,
		string $status,
		string $type,
		string $wiki,
		string $action
	) {
		$this->wiki = $wiki;
		$this->action = $action;
		parent::__construct( $context, $dbService, $linkRenderer, $userFactory, $requester, $status, $type );
	}

	/** @inheritDoc */
	protected function getFieldNames(): array {
		return [
			'request_timestamp' => $this->msg( 'wikideletion-label-requested-date' )->text(),
			'request_wiki' => $this->msg( 'wikideletion-label-wiki' )->text(),
			'request_action' => $this->msg( 'wikideletion-label-action' )->text(),
			'request_actor' => $this->msg( 'wikideletion-label-requester' )->text(),
			'request_status' => $this->msg( 'status' )->text(),
		];
	}

	private function formatTimestamp( $value ): string {
		return htmlspecialchars( $this->getLanguage()->userTimeAndDate(
			$value, $this->getUser()
		) );
	}

	private function formatActorName( int $actorId ): string {
		if ( !isset( $this->actorNameCache[$actorId] ) ) {
			$user = $this->userFactory->newFromActorId( $actorId );
			$this->actorNameCache[$actorId] = $user->getName();
		}

		return htmlspecialchars( $this->actorNameCache[$actorId] );
	}

	protected function formatRowValue( string $name, $value ): string {
		return match ( $name ) {
			'request_timestamp' => $this->formatTimestamp( $value ),
			'request_wiki' => htmlspecialchars( $value ),
			'request_action' => $this->msg( 'wikideletion-action-' . $value )->text(),
			'request_actor' => $this->formatActorName( (int)$value ),
			default => "Unable to format $name",
		};
	}

	protected function formatStatusLabel( string $status ): string {
		return $this->msg( "wikideletion-label-$status" )->text();
	}

	protected function getTableName(): string {
		return 'wikideletion_requests';
	}

	protected function getRequestFields(): array {
		return [
			'request_actor',
			'request_id',
			'request_status',
			'request_timestamp',
			'request_wiki',
			'request_action',
		];
	}

	protected function getExtraConds(): array {
		$conds = [];

		if ( $this->wiki ) {
			$conds['request_wiki'] = $this->wiki;
		}

		if ( $this->action ) {
			$conds['request_action'] = $this->action;
		}

		return $conds;
	}

	protected function getStatusPageName(): string {
		return 'RequestWikiDeletionQueue';
	}
}
