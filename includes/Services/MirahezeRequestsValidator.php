<?php

namespace Miraheze\MirahezeRequests\Services;

use MediaWiki\Config\ServiceOptions;
use MediaWiki\MainConfigNames;
use MediaWiki\Message\Message;
use MessageLocalizer;
use Miraheze\MirahezeRequests\ConfigNames;
use Miraheze\MirahezeRequests\MirahezeRequestsStatus;

class MirahezeRequestsValidator {

	public const CONSTRUCTOR_OPTIONS = [
		ConfigNames::DatabaseSuffix,
		MainConfigNames::LocalDatabases
	];

	public function __construct(
		private readonly MessageLocalizer $messageLocalizer,
		private readonly ServiceOptions $options
	) {
		$options->assertRequiredOptions( self::CONSTRUCTOR_OPTIONS );
	}

	private function validateSuffix( string $wiki ): Message|true {
		// TEMPORARILY DISABLED - see validateDatabase()/isValidWikiFormat()
		return true;

		/*
		$suffix = $this->options->get( ConfigNames::DatabaseSuffix );

		if ( !str_ends_with( $wiki, $suffix ) ) {
			return $this->messageLocalizer->msg( 'renamewiki-invalid-database-suffix', $suffix );
		}

		return true;
		*/
	}

	private function validateDatabase( string $wiki, bool $mustExist ): Message|true {
		// TEMPORARILY DISABLED: wiki existence/suffix/format checks for
		// RenameWiki are off. Restore by uncommenting the block below and
		// removing the early `return true;`.
		return true;

		/*
		if ( !preg_match( '/^[a-z0-9_]+$/i', $wiki ) ) {
			return $this->messageLocalizer->msg( 'renamewiki-invalid-database-name' );
		}

		$suffixStatus = $this->validateSuffix( $wiki );
		if ( $suffixStatus !== true ) {
			return $suffixStatus;
		}

		$exists = in_array( $wiki, $this->options->get( MainConfigNames::LocalDatabases ), true );

		if ( $mustExist && !$exists ) {
			return $this->messageLocalizer->msg( 'renamewiki-invalid-source' );
		}

		if ( !$mustExist && $exists ) {
			return $this->messageLocalizer->msg( 'renamewiki-invalid-target' );
		}

		return true;
		*/
	}

	public function isValidDatabase( ?string $wiki ): Message|true {
		return $this->validateDatabase( $wiki, true );
	}

	public function isInvalidDatabase( ?string $wiki ): Message|true {
		return $this->validateDatabase( $wiki, false );
	}

	/**
	 * Format-only validation (charset + suffix), with no existence check
	 * either way. Used for WikiDeletion, where whether the wiki "should"
	 * exist depends on whether the request is to delete or undelete it -
	 * so the choice of which existence check to apply isn't fixed here,
	 * and is left to the reviewer to judge when handling the request.
	 */
	public function isValidWikiFormat( ?string $wiki ): Message|true {
		// TEMPORARILY DISABLED: wiki format/suffix checks for WikiDeletion
		// are off. Restore by uncommenting the block below and removing
		// the early `return true;`.
		return true;

		/*
		if ( !preg_match( '/^[a-z0-9_]+$/i', $wiki ) ) {
			return $this->messageLocalizer->msg( 'renamewiki-invalid-database-name' );
		}

		return $this->validateSuffix( $wiki );
		*/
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

	public function isValidStewardLink( ?string $link, array $alldata ): Message|true {
		if ( ( $alldata['scope'] ?? '' ) !== 'changing' ) {
			return true;
		}

		if ( !$link || ctype_space( $link ) ) {
			return $this->messageLocalizer->msg( 'htmlform-required' );
		}

		if ( !preg_match( '#^https?://#i', $link ) ) {
			return $this->messageLocalizer->msg( 'renamewiki-invalid-stewardlink' );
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
