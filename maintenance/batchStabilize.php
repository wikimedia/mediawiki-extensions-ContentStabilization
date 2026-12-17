<?php

use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\ContentStabilization\StabilizationBot;
use MediaWiki\Extension\ContentStabilization\StablePoint;
use MediaWiki\Maintenance\Maintenance;
use MediaWiki\Permissions\Authority;

require_once __DIR__ . '/../../../maintenance/Maintenance.php';

class BatchStabilize extends Maintenance {
	public function __construct() {
		parent::__construct();

		$this->addArg( 'pages', 'File with pages to stabilize, newline separated. Reads stdin if omitted '
			. 'and --namespace is not given', false );
		$this->addOption( 'namespace', 'Namespace to stabilize', false, true );
		$this->addOption( 'user', 'Stabilization actor', false, true );
		$this->addOption( 'comment', 'Stabilization comment', false, true );
		$this->addOption( 'verbose', 'Show exceptions' );
	}

	public function execute() {
		$pages = $this->selectPages();
		if ( empty( $pages ) ) {
			$this->output( "No pages to stabilize\n" );
			return;
		}
		$this->output( "Stabilizing " . count( $pages ) . " pages\n" );

		$user = $this->getUser();
		$comment = $this->getComment();
		RequestContext::getMain()->setUser(
			$this->getServiceContainer()->getUserFactory()->newFromUserIdentity( $user->getUser() )
		);

		/** @var \MediaWiki\Extension\ContentStabilization\ContentStabilizer $stabilizer */
		$stabilizer = $this->getServiceContainer()->getService( 'ContentStabilization.Stabilizer' );
		/** @var \MediaWiki\Extension\ContentStabilization\StabilizationLookup $lookup */
		$lookup = $this->getServiceContainer()->getService( 'ContentStabilization.Lookup' );
		$revisionLookup = $this->getServiceContainer()->getRevisionLookup();
		$skipped = $success = $fail = 0;
		foreach ( $pages as $page ) {
			try {
				$revision = $revisionLookup->getRevisionByPageId( $page->page_id );
				if ( !$revision ) {
					throw new Exception( "No revision found for page {$page->page_title}" );
				}
				$existing = $lookup->getStablePointForRevision( $revision );
				if ( $existing instanceof StablePoint ) {
					if ( !$stabilizer->isEligibleForStabilization( $revision->getPage() ) ) {
						throw new Exception( "Page {$page->page_title} is not eligible for stabilization" );
					}
					if ( empty( $stabilizer->getInclusionManager()->getSyncDifference( $existing ) ) ) {
						$skipped++;
						continue;
					}
					$res = $stabilizer->updateStablePoint( $existing, $user, $comment );
				} else {
					$res = $stabilizer->addStablePoint( $revision, $user, $comment );
				}
				if ( $res instanceof StablePoint ) {
					$success++;
				} else {
					throw new Exception( "Failed to stabilize page {$page->page_title}" );
				}
			} catch ( Exception $ex ) {
				if ( $this->hasOption( 'verbose' ) ) {
					$this->error( "{$page->page_title}: {$ex->getMessage()}" );
				}

				$fail++;
			}
		}
		$msg = "Stabilized $success pages, failed to stabilize $fail pages";
		$msg .= $skipped === 0 ? "\n" : ", skipped $skipped pages that are both approved and in sync\n";
		$this->output( $msg );
		if ( $fail > 0 && !$this->hasOption( 'verbose' ) ) {
			$this->output( "Run with --verbose to see why pages failed.\n" );
		}
	}

	/**
	 * @return string
	 */
	public function getComment(): string {
		return $this->getOption( 'comment', 'Batch stabilization' );
	}

	/**
	 * @return Authority
	 */
	private function getUser(): Authority {
		$user = null;
		if ( $this->hasOption( 'user' ) ) {
			$username = $this->getOption( 'user' );
			if ( $username ) {
				$user = $this->getServiceContainer()->getUserFactory()->newFromName( $username );
			}
			if ( !$user || !$user->isRegistered() ) {
				$this->fatalError( "Specified user is invalid" );
			}
		} else {
			$user = new StabilizationBot();
		}

		if ( !$user ) {
			$this->fatalError( "Failed to create user" );
		}

		return $user;
	}

	/**
	 * @return \Wikimedia\Rdbms\IResultWrapper|array
	 */
	private function selectPages() {
		if ( $this->hasArg( 0 ) && $this->hasOption( 'namespace' ) ) {
			$this->fatalError( "Specify either a pages file or --namespace, not both" );
		}
		if ( $this->hasOption( 'namespace' ) ) {
			$namespace = $this->getOption( 'namespace' );
			if ( !is_numeric( $namespace ) ) {
				$namespace = $this->getServiceContainer()->getNamespaceInfo()->getCanonicalIndex( $namespace );
			}
			if ( $namespace === false ) {
				$this->fatalError( "Invalid namespace" );
			}
			return $this->getDB( DB_REPLICA )
				->select(
					'page',
					[ 'page_id', 'page_title' ],
					[ 'page_namespace' => $namespace ],
					__METHOD__
				);
		}
		if ( !$this->hasArg( 0 ) && stream_isatty( STDIN ) ) {
			// Nothing piped in, do not wait for interactive input
			$this->maybeHelp( true );
		}
		return $this->readInPagesFromArg();
	}

	/**
	 * @return array
	 */
	private function readInPagesFromArg() {
		if ( $this->hasArg( 0 ) ) {
			$file = fopen( $this->getArg( 0 ), 'r' );
			if ( !$file ) {
				$this->fatalError( "Unable to read file {$this->getArg( 0 )}" );
			}
		} else {
			$file = $this->getStdin();
		}

		$pages = [];
		for ( $linenum = 1; !feof( $file ); $linenum++ ) {
			$line = trim( fgets( $file ) );
			if ( $line == '' ) {
				continue;
			}
			$title = $this->getServiceContainer()->getTitleFactory()->newFromText( $line );
			if ( !$title ) {
				$this->error( "Invalid page title: " . $line );
				continue;
			}
			$pages[] = (object)[ 'page_id' => $title->getArticleID(), 'page_title' => $title->getPrefixedText() ];
		}

		return $pages;
	}
}

$maintClass = BatchStabilize::class;
require_once RUN_MAINTENANCE_IF_MAIN;
