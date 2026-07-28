<?php

namespace Miraheze\MirahezeRequests\Services;

use MediaWiki\Config\ServiceOptions;
use MediaWiki\Message\Message;
use MessageLocalizer;
use Miraheze\MirahezeRequests\ConfigNames;
use Miraheze\MirahezeRequests\MirahezeRequestsStatus;
use Wikimedia\Rdbms\IConnectionProvider;

class MirahezeRequestsValidator {

	public const CONSTRUCTOR_OPTIONS = [
		ConfigNames::DatabaseSuffix,
	];

	public function __construct(
		private readonly MessageLocalizer $messageLocalizer,
		private readonly ServiceOptions $options,
		private readonly IConnectionProvider $connectionProvider
	) {
		$options->assertRequiredOptions( self::CONSTRUCTOR_OPTIONS );
	}

	private function validateSuffix( string $wiki ): Message|true {
		$suffix = $this->options->get( ConfigNames::DatabaseSuffix );

		if ( !str_ends_with( $wiki, $suffix ) ) {
			return $this->messageLocalizer->msg( 'renamewiki-invalid-database-suffix', $suffix );
		}

		return true;
	}

	/**
	 * Looks up a wiki's row in cw_wikis directly, rather than relying on
	 * $wgLocalDatabases, since that can lag behind the actual database
	 * (e.g. a wiki created moments ago, or one that's been soft-deleted
	 * but not yet purged).
	 */
	private function getWikiRow( string $wiki ): ?object {
		$dbr = $this->connectionProvider->getReplicaDatabase( 'virtual-createwiki-central' );

		return $dbr->newSelectQueryBuilder()
			->select( [ 'wiki_dbname', 'wiki_deleted' ] )
			->from( 'cw_wikis' )
			->where( [ 'wiki_dbname' => $wiki ] )
			->caller( __METHOD__ )
			->fetchRow() ?: null;
	}

	private function validateDatabase( string $wiki, bool $mustExist ): Message|true {
		if ( !preg_match( '/^[a-z0-9_]+$/i', $wiki ) ) {
			return $this->messageLocalizer->msg( 'renamewiki-invalid-database-name' );
		}

		$suffixStatus = $this->validateSuffix( $wiki );
		if ( $suffixStatus !== true ) {
			return $suffixStatus;
		}

		$row = $this->getWikiRow( $wiki );

		if ( $mustExist ) {
			if ( !$row ) {
				return $this->messageLocalizer->msg( 'renamewiki-invalid-source' );
			}

			return true;
		}

		if ( $row ) {
			if ( (int)$row->wiki_deleted === 1 ) {
				return $this->messageLocalizer->msg( 'renamewiki-invalid-target-deleted' );
			}

			return $this->messageLocalizer->msg( 'renamewiki-invalid-target' );
		}

		return true;
	}

	public function isValidDatabase( ?string $wiki ): Message|true {
		return $this->validateDatabase( $wiki, true );
	}

	public function isInvalidDatabase( ?string $wiki ): Message|true {
		return $this->validateDatabase( $wiki, false );
	}

	public function isValidComment( ?string $comment, array $alldata ): Message|true {
		if ( isset( $alldata['submit-comment'] ) && ( !$comment || ctype_space( $comment ) ) ) {
			return $this->messageLocalizer->msg( 'htmlform-required' );
		}

		return true;
	}

	public function isValidReason( ?string $reason ): Message|true {
		if ( !$reason || ctype_space( $reason ) ) {
			return $this->messageLocalizer->msg( 'htmlform-required' );
		}

		return true;
	}

	public function isValidStatus( ?string $status ): bool {
		if ( $status === MirahezeRequestsStatus::STATUS_COMPLETE ) {
			return false;
		}
		return true;
	}
}
