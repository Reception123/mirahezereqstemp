<?php

namespace Miraheze\MirahezeRequests;

use MediaWiki\Config\Config;
use MediaWiki\Config\ServiceOptions;
use MediaWiki\Context\RequestContext;
use MediaWiki\MediaWikiServices;
use Miraheze\MirahezeRequests\Requests\RenameWikiRequestManager;
use Miraheze\MirahezeRequests\Requests\RequestAccountManager;
use Miraheze\MirahezeRequests\Requests\WikiDeletionRequestManager;
use Miraheze\MirahezeRequests\Services\MirahezeRequestsDatabaseService;
use Miraheze\MirahezeRequests\Services\MirahezeRequestsValidator;

return [
	'RequestAccountManager' => static function ( MediaWikiServices $services ): RequestAccountManager {
		return new RequestAccountManager(
			$services->getJobQueueGroupFactory(),
			$services->get( 'MirahezeRequestsDatabaseService' ),
			$services->getUserFactory(),
			$services->getBlockManager(),
			$services->get( 'MirahezeRequestsConfig' ),
			$services->getUserGroupManager()
		);
	},
	'RenameWikiRequestManager' => static function ( MediaWikiServices $services ): RenameWikiRequestManager {
		return new RenameWikiRequestManager(
			$services->getActorStoreFactory(),
			$services->getExtensionRegistry(),
			$services->getJobQueueGroupFactory(),
			$services->getLinkRenderer(),
			RequestContext::getMain(),
			$services->get( 'MirahezeRequestsConfig' ),
			$services->get( 'MirahezeRequestsDatabaseService' ),
			$services->getUserFactory(),
			$services->getUserGroupManagerFactory(),
			$services->has( 'ManageWikiModuleFactory' )
				? $services->get( 'ManageWikiModuleFactory' )
				: null
		);
	},
	'WikiDeletionRequestManager' => static function ( MediaWikiServices $services ): WikiDeletionRequestManager {
		return new WikiDeletionRequestManager(
			$services->getActorStoreFactory(),
			$services->getExtensionRegistry(),
			$services->getJobQueueGroupFactory(),
			$services->getLinkRenderer(),
			RequestContext::getMain(),
			$services->get( 'MirahezeRequestsDatabaseService' ),
			$services->getUserFactory(),
			$services->getUserGroupManagerFactory(),
			$services->has( 'ManageWikiModuleFactory' )
				? $services->get( 'ManageWikiModuleFactory' )
				: null
		);
	},
	'MirahezeRequestsConfig' => static function ( MediaWikiServices $services ): Config {
		return $services->getConfigFactory()->makeConfig( 'MirahezeRequests' );
	},
	'MirahezeRequestsDatabaseService' => static function ( MediaWikiServices $services ): MirahezeRequestsDatabaseService {
		return new MirahezeRequestsDatabaseService( $services->getConnectionProvider() );
	},
	'MirahezeRequestsValidator' => static function ( MediaWikiServices $services ) {
		return new MirahezeRequestsValidator(
			RequestContext::getMain(),
			new ServiceOptions(
				MirahezeRequestsValidator::CONSTRUCTOR_OPTIONS,
				$services->get( 'MirahezeRequestsConfig' )
			)
		);
	}
];
