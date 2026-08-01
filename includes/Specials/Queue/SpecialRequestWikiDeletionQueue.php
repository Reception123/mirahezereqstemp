<?php

namespace Miraheze\MirahezeRequests\Specials\Queue;

use MediaWiki\User\UserFactory;
use Miraheze\MirahezeRequests\Requests\WikiDeletionRequestManager;
use Miraheze\MirahezeRequests\Services\MirahezeRequestsDatabaseService;
use Miraheze\MirahezeRequests\Services\MirahezeRequestsValidator;
use Miraheze\MirahezeRequests\Specials\Pager\WikiDeletionRequestQueuePager;
use Miraheze\MirahezeRequests\Specials\Viewer\RequestViewer;
use Miraheze\MirahezeRequests\Specials\Viewer\WikiDeletionRequestViewer;

class SpecialRequestWikiDeletionQueue extends RequestQueue {
	private WikiDeletionRequestManager $requestManager;
	private MirahezeRequestsValidator $validator;

	public function __construct(
		MirahezeRequestsDatabaseService $dbService,
		WikiDeletionRequestManager $requestManager,
		MirahezeRequestsValidator $validator,
		UserFactory $userFactory
	) {
		parent::__construct(
			'RequestWikiDeletionQueue',
			'handle-wikideletion-requests',
			$dbService,
			$userFactory
		);
		$this->requestManager = $requestManager;
		$this->validator = $validator;
	}

	protected function makeViewer(): RequestViewer {
		return new WikiDeletionRequestViewer(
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
			'wiki' => $req->getText( 'wiki' ),
			'action' => $req->getText( 'action' ),
		];
	}

	protected function buildFilterFormDescriptor( array $filters ): array {
		return [
			'info' => [
				'type' => 'info',
				'default' => $this->msg( 'wikideletionrequestqueue' )->text(),
			],
			'wiki' => [
				'type' => 'text',
				'name' => 'wiki',
				'label-message' => 'wikideletion-label-wiki',
				'default' => $filters['wiki'],
			],
			'action' => [
				'type' => 'select',
				'name' => 'action',
				'label-message' => 'wikideletion-label-action',
				'options' => [
					'All' => '',
					$this->msg( 'wikideletion-action-delete' )->text() => 'delete',
					$this->msg( 'wikideletion-action-undelete' )->text() => 'undelete',
				],
				'default' => $filters['action'],
			],
			'requester' => [
				'type' => 'user',
				'name' => 'requester',
				'label-message' => 'wikideletion-label-requester',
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

	protected function buildPager( array $filters, string $type ): WikiDeletionRequestQueuePager {
		return new WikiDeletionRequestQueuePager(
			$this->getContext(),
			$this->dbService,
			$this->getLinkRenderer(),
			$this->userFactory,
			$filters['requester'],
			$filters['status'],
			$type,
			$filters['wiki'],
			$filters['action']
		);
	}
}
