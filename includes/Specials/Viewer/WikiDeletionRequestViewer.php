<?php

namespace Miraheze\MirahezeRequests\Specials\Viewer;

use MediaWiki\Config\Config;
use MediaWiki\Context\IContextSource;
use MediaWiki\Exception\UserNotLoggedIn;
use MediaWiki\Html\Html;
use MediaWiki\HTMLForm\HTMLForm;
use MediaWiki\Linker\Linker;
use MediaWiki\User\User;
use Miraheze\MirahezeRequests\CodexHTMLFormTabs;
use Miraheze\MirahezeRequests\ConfigNames;
use Miraheze\MirahezeRequests\Requests\WikiDeletionRequestManager;
use Miraheze\MirahezeRequests\Services\MirahezeRequestsValidator;
use Wikimedia\Codex\Utility\Codex;

class WikiDeletionRequestViewer extends RequestViewer {

	public function __construct(
		private readonly Config $config,
		private readonly MirahezeRequestsValidator $validator,
		private readonly IContextSource $context,
		private readonly WikiDeletionRequestManager $requestManager
	) {
	}

	public function getFormDescriptor(): array {
		$codex = new Codex();
		$user = $this->context->getUser();
		$authority = $this->context->getAuthority();

		if ( $this->requestManager->isLocked() ) {
			$this->context->getOutput()->addHTML(
				Html::errorBox( $this->context->msg( 'wikideletion-request-locked' )->escaped() )
			);
		}

		$formDescriptor = [
			'wiki' => [
				'label-message' => 'wikideletion-label-wiki',
				'type' => 'text',
				'readonly' => true,
				'section' => 'details',
				'default' => $this->requestManager->getWiki(),
			],
			'action' => [
				'label-message' => 'wikideletion-label-action',
				'type' => 'text',
				'readonly' => true,
				'section' => 'details',
				'default' => $this->context->msg(
					'wikideletion-action-' . $this->requestManager->getAction()
				)->text(),
			],
			'requester' => [
				'label-message' => 'wikideletion-label-requester',
				'type' => 'info',
				'section' => 'details',
				'default' => htmlspecialchars( $this->requestManager->getRequester()->getName() ) .
					Linker::userToolLinks(
						$this->requestManager->getRequester()->getId(),
						$this->requestManager->getRequester()->getName()
					),
				'raw' => true,
			],
			'requestedDate' => [
				'label-message' => 'wikideletion-label-requested-date',
				'type' => 'info',
				'section' => 'details',
				'default' => $this->context->getLanguage()->timeanddate(
					$this->requestManager->getTimestamp(), true
				),
			],
			'status' => [
				'label-message' => 'wikideletion-label-status',
				'type' => 'text',
				'readonly' => true,
				'section' => 'details',
				'default' => $this->context->msg(
					'wikideletion-label-' . $this->requestManager->getStatus()
				)->text(),
			],
			'reason' => [
				'type' => 'textarea',
				'rows' => 6,
				'readonly' => true,
				'label-message' => 'wikideletion-label-reason',
				'default' => $this->requestManager->getReason(),
				'raw' => true,
				'section' => 'details',
			],
		];

		foreach ( $this->requestManager->getComments() as $comment ) {
			$formDescriptor[ 'comment' . $comment['timestamp'] ] = [
				'type' => 'textarea',
				'readonly' => true,
				'section' => 'comments',
				'rows' => 6,
				'label-message' => [
					'wikideletion-header-comment-withtimestamp',
					$comment['user']->getName(),
					$this->context->getLanguage()->timeanddate( $comment['timestamp'], true ),
				],
				'default' => $comment['comment'],
			];
		}

		if (
			$authority->isAllowed( 'handle-wikideletion-requests' ) ||
			$user->getActorId() === $this->requestManager->getRequester()->getActorId()
		) {
			$formDescriptor += [
				'comment' => [
					'type' => 'textarea',
					'rows' => 6,
					'label-message' => 'wikideletion-label-comment',
					'section' => 'comments',
					'validation-callback' => [ $this->validator, 'isValidComment' ],
					'disabled' => $this->requestManager->isLocked(),
				],
				'submit-comment' => [
					'type' => 'submit',
					'buttonlabel-message' => 'wikideletion-label-add-comment',
					'disabled' => $this->requestManager->isLocked(),
					'section' => 'comments',
				],
				'edit-wiki' => [
					'label-message' => 'wikideletion-label-wiki',
					'type' => 'text',
					'section' => 'editing',
					'required' => true,
					'default' => $this->requestManager->getWiki(),
					'validation-callback' => [ $this->validator, 'isValidWikiFormat' ],
					'disabled' => $this->requestManager->isLocked(),
				],
				'edit-action' => [
					'label-message' => 'wikideletion-label-action',
					'type' => 'select',
					'section' => 'editing',
					'required' => true,
					'options-messages' => [
						'wikideletion-action-delete' => 'delete',
						'wikideletion-action-undelete' => 'undelete',
					],
					'default' => $this->requestManager->getAction(),
					'disabled' => $this->requestManager->isLocked(),
				],
				'edit-reason' => [
					'type' => 'textarea',
					'rows' => 6,
					'label-message' => 'wikideletion-label-reason',
					'section' => 'editing',
					'required' => true,
					'default' => $this->requestManager->getReason(),
					'validation-callback' => [ $this->validator, 'isValidReason' ],
					'disabled' => $this->requestManager->isLocked(),
				],
				'submit-edit' => [
					'type' => 'submit',
					'buttonlabel-message' => 'wikideletion-label-edit-request',
					'disabled' => $this->requestManager->isLocked(),
					'section' => 'editing',
				],
			];
		}

		if ( $authority->isAllowed( 'handle-wikideletion-requests' ) ) {
			$validRequest = true;
			$status = $this->requestManager->getStatus();

			$info = $codex->message()->setContentText(
				$this->context->msg( 'wikideletion-info-groups',
					$this->requestManager->getRequester()->getName(),
					$this->requestManager->getWiki(),
					$this->context->getLanguage()->commaList(
						$this->requestManager->getUserGroupsFromTarget()
					)
				)->text()
			)->build()->getHtml();

			if ( $this->requestManager->getRequester()->getBlock() ) {
				$info .= $codex->message()
					->setContentText( $this->context->msg( 'wikideletion-info-requester-blocked',
						$this->requestManager->getRequester()->getName()
					)->text() )
					->setType( 'warning' )
					->build()->getHtml();
			}

			if ( $this->requestManager->getRequester()->isLocked() ) {
				$info .= $codex->message()
					->setContentText( $this->context->msg( 'wikideletion-info-requester-locked',
						$this->requestManager->getRequester()->getName()
					)->text() )
					->setType( 'error' )
					->build()->getHtml();

				$validRequest = false;
				if ( $status === self::STATUS_PENDING || $status === self::STATUS_INPROGRESS ) {
					$status = self::STATUS_DECLINED;
				}
			}

			$formDescriptor += [
				'handle-info' => [
					'type' => 'info',
					'default' => $info,
					'raw' => true,
					'section' => 'handling',
				],
				'handle-lock' => [
					'type' => 'check',
					'label-message' => 'wikideletion-label-lock',
					'default' => $this->requestManager->isLocked(),
					'section' => 'handling',
				],
			];

			if ( $this->config->get( ConfigNames::WikiDeletionEnableAutomatedJob ) ) {
				$validStatus = !in_array( $status, [
					self::STATUS_COMPLETE,
					self::STATUS_INPROGRESS,
					self::STATUS_STARTING,
				], true );

				$formDescriptor += [
					'handle-status' => [
						'type' => 'select',
						'label-message' => 'wikideletion-label-update-status',
						'options-messages' => array_unique( [
							'wikideletion-label-' . $status => $status,
							'wikideletion-label-pending' => self::STATUS_PENDING,
							'wikideletion-label-inprogress' => self::STATUS_INPROGRESS,
							'wikideletion-label-complete' => self::STATUS_COMPLETE,
						] ),
						'default' => $status,
						'disabled' => !$validRequest,
						'section' => 'handling',
					],
					'submit-handle' => [
						'type' => 'submit',
						'buttonlabel-message' => 'htmlform-submit',
						'section' => 'handling',
					],
					'handle-comment' => [
						'type' => 'textarea',
						'rows' => 6,
						'label-message' => 'wikideletion-label-status-updated-comment',
						'section' => 'handling',
					],
					'submit-start' => [
						'type' => 'submit',
						'buttonlabel-message' => 'wikideletion-label-start',
						'disabled' => !$validRequest || !$validStatus,
						'section' => 'handling',
					],
					'submit-decline' => [
						'type' => 'submit',
						'flags' => [ 'destructive', 'primary' ],
						'buttonlabel-message' => 'wikideletion-label-decline',
						'disabled' => !$validStatus || $status === self::STATUS_DECLINED,
						'section' => 'handling',
					],
				];
			} else {
				$formDescriptor += [
					'handle-status' => [
						'type' => 'select',
						'label-message' => 'wikideletion-label-update-status',
						'options-messages' => [
							'wikideletion-label-pending' => self::STATUS_PENDING,
							'wikideletion-label-inprogress' => self::STATUS_INPROGRESS,
							'wikideletion-label-complete' => self::STATUS_COMPLETE,
							'wikideletion-label-declined' => self::STATUS_DECLINED,
						],
						'default' => $status,
						'disabled' => !$validRequest,
						'section' => 'handling',
					],
					'handle-comment' => [
						'type' => 'textarea',
						'rows' => 6,
						'label-message' => 'wikideletion-label-status-updated-comment',
						'section' => 'handling',
					],
					'submit-handle' => [
						'type' => 'submit',
						'buttonlabel-message' => 'htmlform-submit',
						'section' => 'handling',
					],
				];
			}
		}

		return $formDescriptor;
	}

	public function getForm( int $requestID ): ?CodexHTMLFormTabs {
		$this->requestManager->getById( $requestID );
		$out = $this->context->getOutput();
		if ( $requestID === 0 || !$this->requestManager->exists() ) {
			$out->addHTML(
				Html::errorBox( $this->context->msg( 'wikideletion-unknown' )->escaped() )
			);

			return null;
		}

		$formDescriptor = $this->getFormDescriptor();
		$htmlForm = new CodexHTMLFormTabs( $formDescriptor, $this->context, 'wikideletion-section' );

		$htmlForm->setId( 'wikideletion-request-viewer' );
		$htmlForm->suppressDefaultSubmit();
		$htmlForm->setSubmitCallback(
			function ( array $formData, HTMLForm $form ) {
				$this->submitForm( $formData, $form );
			}
		);

		return $htmlForm;
	}

	/** @throws UserNotLoggedIn */
	protected function submitForm(
		array $formData,
		HTMLForm $form
	): bool {
		$user = $form->getUser();
		if ( !$user->isRegistered() ) {
			throw new UserNotLoggedIn( 'exception-nologin-text', 'exception-nologin' );
		}

		$out = $form->getContext()->getOutput();
		$session = $form->getRequest()->getSession();

		if ( isset( $formData['submit-comment'] ) ) {
			if ( $session->get( 'previous_posted_comment' ) !== $formData['comment'] ) {
				$session->set( 'previous_posted_comment', $formData['comment'] );
				$this->requestManager->addComment( $formData['comment'], $user );
				$out->addHTML(
					Html::successBox( $this->context->msg( 'wikideletion-comment-success' )->escaped() )
				);
				return true;
			}

			$out->addHTML( Html::errorBox( $this->context->msg( 'wikideletion-duplicate-comment' )->escaped() ) );
			return true;
		}

		$session->remove( 'previous_posted_comment' );

		if ( isset( $formData['submit-edit'] ) ) {
			$this->requestManager->startAtomic( __METHOD__ );

			$changes = [];
			if ( $this->requestManager->getReason() !== $formData['edit-reason'] ) {
				$changes[] = $this->context->msg( 'wikideletion-request-edited-reason' )->plaintextParams(
					$this->requestManager->getReason(),
					$formData['edit-reason']
				)->escaped();

				$this->requestManager->setReason( $formData['edit-reason'] );
			}

			if ( $this->requestManager->getWiki() !== $formData['edit-wiki'] ) {
				$changes[] = $this->context->msg( 'wikideletion-request-edited-wiki' )->plaintextParams(
					$this->requestManager->getWiki(),
					$formData['edit-wiki']
				)->escaped();

				$this->requestManager->setWiki( $formData['edit-wiki'] );
			}

			if ( $this->requestManager->getAction() !== $formData['edit-action'] ) {
				$changes[] = $this->context->msg( 'wikideletion-request-edited-action' )->plaintextParams(
					$this->requestManager->getAction(),
					$formData['edit-action']
				)->escaped();

				$this->requestManager->setAction( $formData['edit-action'] );
			}

			if ( !$changes ) {
				$this->requestManager->endAtomic( __METHOD__ );

				$out->addHTML( Html::errorBox( $this->context->msg( 'wikideletion-no-changes' )->escaped() ) );

				return true;
			}

			if ( $this->requestManager->getStatus() === self::STATUS_DECLINED ) {
				$this->requestManager->setStatus( self::STATUS_PENDING );

				$comment = $this->context->msg( 'wikideletion-request-reopened', $user->getName() )->rawParams(
					implode( "\n\n", $changes )
				)->inContentLanguage()->escaped();

				$this->requestManager->logStatusUpdate( $comment, self::STATUS_PENDING, $user );

				$this->requestManager->addComment( $comment, User::newSystemUser( 'WikiDeletion Extension' ) );

				$this->requestManager->sendNotification(
					$comment, 'wikideletion-request-status-update', $user
				);
			} else {
				$comment = $this->context->msg( 'wikideletion-request-edited', $user->getName() )->rawParams(
					implode( "\n\n", $changes )
				)->inContentLanguage()->escaped();

				$this->requestManager->addComment( $comment, User::newSystemUser( 'WikiDeletion Extension' ) );
			}

			$this->requestManager->endAtomic( __METHOD__ );

			$out->addHTML( Html::successBox( $this->context->msg( 'wikideletion-edit-success' )->escaped() ) );

			return true;
		}

		if ( isset( $formData['submit-handle'] ) ) {
			$this->requestManager->startAtomic( __METHOD__ );
			$changes = [];

			if ( $this->requestManager->isLocked() !== (bool)$formData['handle-lock'] ) {
				$changes[] = $this->requestManager->isLocked() ?
					'unlocked' : 'locked';

				$this->requestManager->setLocked( (int)$formData['handle-lock'] );
			}

			if (
				!isset( $formData['handle-status'] ) ||
				$this->requestManager->getStatus() === $formData['handle-status']
			) {
				$this->requestManager->endAtomic( __METHOD__ );

				if ( !$changes ) {
					$out->addHTML( Html::errorBox( $this->context->msg( 'wikideletion-no-changes' )->escaped() ) );
					return true;
				}

				if ( in_array( 'locked', $changes, true ) ) {
					$out->addHTML(
						Html::successBox( $this->context->msg( 'wikideletion-success-locked' )->escaped() )
					);
				}

				if ( in_array( 'unlocked', $changes, true ) ) {
					$out->addHTML(
						Html::successBox( $this->context->msg( 'wikideletion-success-unlocked' )->escaped() )
					);
				}

				return true;
			}

			if ( isset( $formData['handle-status'] ) ) {
				if ( $this->config->get( ConfigNames::WikiDeletionEnableAutomatedJob ) ) {
					$formData['handle-comment'] = '';
				}

				$this->handleStatusUpdate( $formData, $user );
				$this->requestManager->endAtomic( __METHOD__ );
				return true;
			}
		}

		if (
			$this->requestManager->getStatus() === self::STATUS_COMPLETE ||
			$this->requestManager->getStatus() === self::STATUS_INPROGRESS ||
			$this->requestManager->getStatus() === self::STATUS_STARTING
		) {
			$out->addHTML( Html::errorBox(
				$this->context->msg( 'wikideletion-status-conflict' )->escaped()
			) );

			return true;
		}

		if ( isset( $formData['submit-decline'] ) ) {
			$formData['handle-status'] = self::STATUS_DECLINED;
			$this->requestManager->startAtomic( __METHOD__ );
			$this->handleStatusUpdate( $formData, $user );
			$this->requestManager->endAtomic( __METHOD__ );
			return true;
		}

		if ( isset( $formData['submit-start'] ) ) {
			if ( $this->requestManager->getStatus() === self::STATUS_COMPLETE ) {
				// Don't rerun a job that is already completed.
				return true;
			}

			$this->requestManager->setStatus( self::STATUS_STARTING );
			$this->requestManager->executeJob( $user->getName() );
			$out->addHTML( Html::successBox(
				$this->context->msg( 'wikideletion-started' )->escaped()
			) );
		}
		return true;
	}

	private function handleStatusUpdate( array $formData, User $user ): void {
		$this->requestManager->setStatus( $formData['handle-status'] );
		$statusMessage = $this->context->msg( 'wikideletion-label-' . $formData['handle-status'] )
			->inContentLanguage()
			->text();

		$comment = $this->context->msg( 'wikideletion-status-updated', mb_strtolower( $statusMessage ) )
			->inContentLanguage()
			->escaped();

		if ( $formData['handle-comment'] ) {
			$commentUser = User::newSystemUser( 'WikiDeletion Status Update' );

			$comment .= "\n" . $this->context->msg( 'wikideletion-comment-given', $user->getName() )
				->inContentLanguage()
				->escaped();

			$comment .= ' ' . $formData['handle-comment'];
		}

		$this->requestManager->addComment( $comment, $commentUser ?? $user );
		$this->requestManager->logStatusUpdate(
			$formData['handle-comment'], $formData['handle-status'], $user
		);

		$this->requestManager->sendNotification(
			$comment, 'wikideletion-request-status-update', $user
		);

		$this->context->getOutput()->addHTML( Html::successBox(
			$this->context->msg( 'wikideletion-status-updated-success' )->escaped()
		) );
	}
}
