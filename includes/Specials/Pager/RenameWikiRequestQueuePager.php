<?php

namespace Miraheze\MirahezeRequests\Specials\Pager;

use MediaWiki\Context\IContextSource;
use MediaWiki\Linker\LinkRenderer;
use MediaWiki\User\UserFactory;
use Miraheze\MirahezeRequests\Services\MirahezeRequestsDatabaseService;

class RenameWikiRequestQueuePager extends RequestQueuePager {

	private array $actorNameCache = [];
	private string $oldwiki;
	private string $newwiki;

	public function __construct(
		IContextSource $context,
		MirahezeRequestsDatabaseService $dbService,
		LinkRenderer $linkRenderer,
		UserFactory $userFactory,
		string $requester,
		string $status,
		string $type,
		string $oldwiki,
		string $newwiki
	) {
		parent::__construct( $context, $dbService, $linkRenderer, $userFactory, $requester, $status, $type );
		$this->oldwiki = $oldwiki;
		$this->newwiki = $newwiki;
	}

	/** @inheritDoc */
	protected function getFieldNames(): array {
		return [
			'request_timestamp' => $this->msg( 'renamewiki-label-requested-date' )->text(),
			'request_oldwiki' => $this->msg( 'renamewiki-label-oldwiki' )->text(),
			'request_newwiki' => $this->msg( 'renamewiki-label-newwiki' )->text(),
			'request_actor' => $this->msg( 'renamewiki-label-requester' )->text(),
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
			'request_oldwiki', 'request_newwiki' => htmlspecialchars( $value ),
			'request_actor' => $this->formatActorName( (int)$value ),
			default => "Unable to format $name",
		};
	}

	protected function formatStatusLabel( string $status ): string {
		return $this->msg( "renamewiki-label-$status" )->text();
	}

	protected function getTableName(): string {
		return 'renamewiki_requests';
	}

	protected function getRequestFields(): array {
		return [
			'request_actor',
			'request_id',
			'request_status',
			'request_timestamp',
			'request_oldwiki',
			'request_newwiki',
		];
	}

	protected function getExtraConds(): array {
		$conds = [];

		if ( $this->oldwiki ) {
			$conds['request_oldwiki'] = $this->oldwiki;
		}

		if ( $this->newwiki ) {
			$conds['request_newwiki'] = $this->newwiki;
		}

		return $conds;
	}

	protected function getStatusPageName(): string {
		return 'RequestRenameWikiQueue';
	}
}
