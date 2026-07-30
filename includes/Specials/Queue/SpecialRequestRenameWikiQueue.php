<?php

namespace Miraheze\MirahezeRequests\Specials\Queue;

use MediaWiki\User\UserFactory;
use Miraheze\MirahezeRequests\Requests\RenameWikiRequestManager;
use Miraheze\MirahezeRequests\Services\MirahezeRequestsDatabaseService;
use Miraheze\MirahezeRequests\Services\MirahezeRequestsValidator;
use Miraheze\MirahezeRequests\Specials\Pager\RenameWikiRequestQueuePager;
use Miraheze\MirahezeRequests\Specials\Viewer\RenameWikiRequestViewer;
use Miraheze\MirahezeRequests\Specials\Viewer\RequestViewer;

class SpecialRequestRenameWikiQueue extends RequestQueue {
	private RenameWikiRequestManager $requestManager;
	private MirahezeRequestsValidator $validator;

	public function __construct(
		MirahezeRequestsDatabaseService $dbService,
		RenameWikiRequestManager $requestManager,
		MirahezeRequestsValidator $validator,
		UserFactory $userFactory
	) {
		parent::__construct(
			'RequestRenameWikiQueue',
			'handle-renamewiki-requests',
			$dbService,
			$userFactory
		);
		$this->requestManager = $requestManager;
		$this->validator = $validator;
	}

	protected function makeViewer(): RequestViewer {
		return new RenameWikiRequestViewer(
			$this->getConfig(),
			$this->validator,
			$this->getContext(),
			$this->requestManager
		);
	}

	protected function getFiltersFromRequest(): array {
		$req = $this->getRequest();
		return [
			'requester' => $req->getText( 'requester' ),
			'status' => $req->getText( 'status' ),
			'oldwiki' => $req->getText( 'oldwiki' ),
			'newwiki' => $req->getText( 'newwiki' ),
		];
	}

	protected function buildFilterFormDescriptor( array $filters ): array {
		return [
			'info' => [
				'type' => 'info',
				'default' => $this->msg( 'renamewikirequestqueue' )->text(),
			],
			'oldwiki' => [
				'type' => 'text',
				'name' => 'oldwiki',
				'label-message' => 'renamewiki-label-oldwiki',
				'default' => $filters['oldwiki'],
			],
			'newwiki' => [
				'type' => 'text',
				'name' => 'newwiki',
				'label-message' => 'renamewiki-label-newwiki',
				'default' => $filters['newwiki'],
			],
			'requester' => [
				'type' => 'user',
				'name' => 'requester',
				'label-message' => 'renamewiki-label-requester',
				'exist' => true,
				'default' => $filters['requester'],
			],
			'status' => [
				'type' => 'select',
				'name' => 'status',
				'label-message' => 'status',
				'options' => self::HTMLFORMOPTIONS,
				'default' => $filters['status'] ?: '*',
			],
		];
	}

	protected function buildPager( array $filters, string $type ): RenameWikiRequestQueuePager {
		return new RenameWikiRequestQueuePager(
			$this->getContext(),
			$this->dbService,
			$this->getLinkRenderer(),
			$this->userFactory,
			$filters['requester'],
			$filters['status'],
			$type,
			$filters['oldwiki'],
			$filters['newwiki']
		);
	}
}
