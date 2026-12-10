<?php

namespace MediaWiki\Extension\ContentStabilization\Storage;

use DateTime;
use Exception;
use MediaWiki\Extension\ContentStabilization\StableFilePoint;
use MediaWiki\Extension\ContentStabilization\StablePoint;
use MediaWiki\FileRepo\File\File;
use MediaWiki\FileRepo\RepoGroup;
use MediaWiki\Page\PageIdentity;
use MediaWiki\Permissions\Authority;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\RevisionStore;
use MediaWiki\User\ActorNormalization;
use MediaWiki\User\User;
use MediaWiki\User\UserFactory;
use MediaWiki\User\UserIdentity;
use stdClass;
use Wikimedia\ObjectCache\HashBagOStuff;
use Wikimedia\ObjectCache\WANObjectCache;
use Wikimedia\Rdbms\ILoadBalancer;
use Wikimedia\Rdbms\ResultWrapper;

/**
 * @private to ContentStabilization
 */
class StablePointStore {
	/** @var ILoadBalancer */
	private $loadBalancer;

	/** @var UserFactory */
	private $userFactory;

	/** @var RevisionStore */
	private $revisionStore;

	/** @var RepoGroup */
	private $repoGroup;
	/** @var HashBagOStuff */
	private $operationalCache;

	/** @var WANObjectCache */
	private $mainCache;

	/** @var ActorNormalization */
	private $actorNormalization;

	/** @var \Wikimedia\Rdbms\Database|null */
	private $db = null;

	/**
	 * @param ILoadBalancer $loadBalancer
	 * @param UserFactory $userFactory
	 * @param RevisionStore $revisionStore
	 * @param RepoGroup $repoGroup
	 * @param WANObjectCache $mainCache
	 * @param ActorNormalization $actorNormalization
	 */
	public function __construct(
		ILoadBalancer $loadBalancer, UserFactory $userFactory,
		RevisionStore $revisionStore, RepoGroup $repoGroup, WANObjectCache $mainCache,
		ActorNormalization $actorNormalization
	) {
		$this->loadBalancer = $loadBalancer;
		$this->userFactory = $userFactory;
		$this->revisionStore = $revisionStore;
		$this->repoGroup = $repoGroup;
		$this->operationalCache = new HashBagOStuff();
		$this->mainCache = $mainCache;
		$this->actorNormalization = $actorNormalization;
	}

	/**
	 * @param array|null $conds
	 * @param string $method
	 * @return StablePoint[]
	 * @throws Exception
	 */
	public function query( ?array $conds = [], string $method = __METHOD__ ): array {
		$res = $this->rawQuery( $conds, $method );

		$points = [];
		foreach ( $res as $row ) {
			$points[] = $this->stablePointFromRow( $row );
		}
		return array_filter( $points );
	}

	/**
	 * @param PageIdentity $page
	 *
	 * @return array
	 */
	public function getStableRevisionIds( PageIdentity $page ): array {
		$cacheKey = $this->makeGlobalCacheKey( $page, 'stable-revisions' );
		$cached = $this->mainCache->get( $cacheKey );
		$this->assertDB();
		if ( !is_array( $cached ) ) {
			$res = $this->db->select(
				'stable_points',
				[ 'sp_revision' ],
				[ 'sp_page' => $page->getId() ],
				__METHOD__,
				[ 'ORDER BY' => 'sp_revision ASC' ]
			);

			$cached = [];
			foreach ( $res as $row ) {
				$cached[] = (int)$row->sp_revision;
			}
			$this->mainCache->set( $cacheKey, $cached, $this->mainCache::TTL_DAY );
		}

		return $cached;
	}

	/**
	 * @param array $conds
	 * @param string $method
	 * @return StablePoint|null
	 * @throws Exception
	 */
	public function getLatestMatchingPoint( $conds = [], string $method = __METHOD__ ): ?StablePoint {
		$row = $this->fetchOne( $conds, $method );
		if ( !$row ) {
			return null;
		}
		return $this->stablePointFromRow( $row );
	}

	/**
	 * @param array $conds
	 * @param PageIdentity $cacheForPage
	 * @param string $method
	 * @return StablePoint|null
	 * @throws Exception
	 */
	public function getLatestMatchingWithCache(
		array $conds, PageIdentity $cacheForPage, string $method = __METHOD__
	): ?StablePoint {
		$cacheKey = $this->makeGlobalCacheKey( $cacheForPage, 'stable-point' );
		$row = $this->mainCache->get( $cacheKey );
		if ( !$row ) {
			$row = $this->fetchOne( $conds, $method );
			$this->mainCache->set( $cacheKey, $row, $this->mainCache::TTL_DAY );
		}
		if ( !$row ) {
			return null;
		}
		return $this->stablePointFromRow( $row );
	}

	/**
	 * @param string $timestamp
	 * @return string
	 */
	public function timestamp( string $timestamp ): string {
		$this->assertDB();
		$timestamp = wfTimestamp( TS_MW, $timestamp );
		if ( !$timestamp ) {
			return '';
		}
		return $this->db->timestamp( $timestamp );
	}

	/**
	 * @param array $conds
	 * @param string $method
	 * @return stdClass|null
	 */
	private function fetchOne( array $conds = [], string $method = __METHOD__ ): ?stdClass {
		$res = $this->rawQuery( $conds, $method );
		if ( !$res->numRows() ) {
			return null;
		}
		$res->seek( 0 );
		$row = $res->fetchObject();
		if ( !$row ) {
			return null;
		}
		return (object)$row;
	}

	/**
	 * @param stdClass $row
	 *
	 * @return StablePoint|null
	 * @throws Exception
	 */
	private function stablePointFromRow( $row ): ?StablePoint {
		$rowHash = 'row:' . md5( serialize( $row ) );
		if ( $this->operationalCache->hasKey( $rowHash ) ) {
			return $this->operationalCache->get( $rowHash );
		}
		$revision = $this->revisionStore->getRevisionById( $row->sp_revision );
		if ( $revision instanceof RevisionRecord === false ) {
			return null;
		}

		$actor = $this->approverFromRow( $row );
		$time = DateTime::createFromFormat( 'YmdHis', wfTimestamp( TS_MW, $row->sp_time ) );
		$file = $this->maybeGetFile( $revision, $row );
		if ( $file ) {
			$this->operationalCache->set( $rowHash, new StableFilePoint(
				$file, $revision, $actor, $time, $row->sp_comment ?? ''
			) );
			$stablePoint = new StableFilePoint( $file, $revision, $actor, $time, $row->sp_comment ?? '' );
		} else {
			$stablePoint = new StablePoint( $revision, $actor, $time, $row->sp_comment ?? '' );
		}

		$this->operationalCache->set( $rowHash, $stablePoint );
		return $stablePoint;
	}

	/**
	 * @param stdClass $row
	 *
	 * @return User
	 */
	private function approverFromRow( stdClass $row ): User {
		if ( isset( $row->actor_name ) ) {
			return $this->userFactory->newFromAnyId(
				$row->actor_user !== null ? (int)$row->actor_user : null,
				$row->actor_name,
				(int)$row->sp_actor
			);
		}
		// Rows not (yet) backfilled, or cached before sp_actor was introduced
		return $this->userFactory->newFromId( (int)( $row->sp_user ?? 0 ) );
	}

	/**
	 * @param UserIdentity $user
	 *
	 * @return int
	 */
	private function getActorIdForWrite( UserIdentity $user ): int {
		if ( !$user->isRegistered() ) {
			return 0;
		}
		return $this->actorNormalization->acquireActorId( $user, $this->db );
	}

	/**
	 * @param RevisionRecord $revisionRecord
	 * @param Authority $approver
	 * @param string $comment
	 *
	 * @return void
	 */
	public function insertStablePoint( RevisionRecord $revisionRecord, Authority $approver, string $comment ) {
		$this->db = $this->loadBalancer->getConnection( DB_PRIMARY );
		$res = $this->db->insert(
			'stable_points',
			[
				'sp_page' => $revisionRecord->getPage()->getId(),
				'sp_revision' => $revisionRecord->getId(),
				'sp_time' => $this->db->timestamp(),
				'sp_user' => $approver->getUser()->getId(),
				'sp_actor' => $this->getActorIdForWrite( $approver->getUser() ),
				'sp_comment' => $comment,
			],
			__METHOD__
		);
		$this->maybeInsertFileStablePoint( $revisionRecord );

		if ( !$res ) {
			throw new \RuntimeException( 'Failed to insert stable point' );
		}
	}

	/**
	 * @param StablePoint $point
	 *
	 * @return void
	 */
	public function removeStablePoint( StablePoint $point ) {
		$this->db = $this->loadBalancer->getConnection( DB_PRIMARY );
		$res = $this->db->delete(
			'stable_points',
			[
				'sp_page' => $point->getRevision()->getPage()->getId(),
				'sp_revision' => $point->getRevision()->getId(),
			],
			__METHOD__
		);
		$res2 = $this->db->delete(
			'stable_file_points',
			[ 'sfp_revision' => $point->getRevision()->getId() ],
			__METHOD__
		);

		if ( !$res || !$res2 ) {
			throw new \RuntimeException( 'Failed to remove stable point' );
		}
	}

	/**
	 * @param StablePoint $point
	 * @param RevisionRecord $revisionRecord
	 * @param Authority $approver
	 * @param string $comment
	 *
	 * @return void
	 */
	public function updateStablePoint(
		StablePoint $point, RevisionRecord $revisionRecord, Authority $approver, string $comment
	) {
		$this->db = $this->loadBalancer->getConnection( DB_PRIMARY );
		$res = $this->db->update(
			'stable_points',
			[
				'sp_revision' => $revisionRecord->getId(),
				'sp_user' => $approver->getUser()->getId(),
				'sp_actor' => $this->getActorIdForWrite( $approver->getUser() ),
				'sp_time' => $this->db->timestamp(),
				'sp_comment' => $comment,
			],
			[
				'sp_page' => $point->getRevision()->getPage()->getId(),
				'sp_revision' => $point->getRevision()->getId(),
			],
			__METHOD__
		);
		$this->maybeUpdateFileStablePoint( $revisionRecord );

		if ( !$res ) {
			throw new \RuntimeException( 'Failed to update stable point' );
		}
	}

	/**
	 * @param PageIdentity $page
	 *
	 * @return void
	 */
	public function removeStablePointsForPage( PageIdentity $page ) {
		$this->db = $this->loadBalancer->getConnection( DB_PRIMARY );
		$this->db->startAtomic( __METHOD__ );
		$res = $this->db->delete(
			'stable_points',
			[
				'sp_page' => $page->getId(),
			],
			__METHOD__
		);
		$this->db->delete(
			'stable_file_points',
			[
				'sfp_page' => $page->getId(),
			],
			__METHOD__
		);
		$this->db->endAtomic( __METHOD__ );

		if ( !$res ) {
			throw new \RuntimeException( 'Failed to remove stable points for page' );
		}
	}

	/**
	 * @param PageIdentity|null $page
	 * @return void
	 */
	public function clearCache( ?PageIdentity $page = null ) {
		$this->operationalCache->clear();
		if ( $page === null ) {
			return;
		}
		$this->mainCache->delete( $this->makeGlobalCacheKey( $page, 'stable-point' ) );
		$this->mainCache->delete( $this->makeGlobalCacheKey( $page, 'stable-revisions' ) );
	}

	/**
	 * @param array|null $conds
	 * @param string $method
	 * @return ResultWrapper
	 */
	private function rawQuery( ?array $conds, string $method = __METHOD__ ): ResultWrapper {
		$cacheKey = __METHOD__ . md5( json_encode( $conds ) );
		if ( $this->operationalCache->hasKey( $cacheKey ) ) {
			return $this->operationalCache->get( $cacheKey );
		}
		$this->assertDB();
		$res = $this->db->select(
			[ 'stable_points', 'stable_file_points', 'actor' ],
			[
				'sp_page', 'sp_revision', 'sp_time', 'sp_user', 'sp_actor', 'sp_comment',
				'sfp_file_timestamp', 'sfp_file_sha1', 'actor_user', 'actor_name'
			],
			$conds,
			$method,
			[ 'ORDER BY' => 'sp_revision DESC' ],
			[
				'stable_file_points' => [ 'LEFT JOIN', 'sfp_revision = sp_revision' ],
				'actor' => [ 'LEFT JOIN', 'actor_id = sp_actor' ],
			],
		);

		$this->operationalCache->set( $cacheKey, $res );
		return $res;
	}

	/**
	 * @param RevisionRecord $revisionRecord
	 *
	 * @return bool
	 */
	private function maybeInsertFileStablePoint( RevisionRecord $revisionRecord ): bool {
		if ( $revisionRecord->getPage()->getNamespace() !== NS_FILE ) {
			return true;
		}
		$file = $this->repoGroup->getLocalRepo()->findFile( $revisionRecord->getPage() );
		if ( !$file ) {
			return false;
		}
		$this->assertDB();
		return $this->db->insert(
			'stable_file_points',
			[
				'sfp_revision' => $revisionRecord->getId(),
				'sfp_page' => $revisionRecord->getPage()->getId(),
				'sfp_file_timestamp' => $this->timestamp( $file->getTimestamp() ),
				'sfp_file_sha1' => $file->getSha1()
			],
			__METHOD__
		);
	}

	/**
	 * @param RevisionRecord $revisionRecord
	 *
	 * @return bool
	 */
	private function maybeUpdateFileStablePoint( RevisionRecord $revisionRecord ): bool {
		if ( $revisionRecord->getPage()->getNamespace() !== NS_FILE ) {
			return true;
		}
		$file = $this->repoGroup->getLocalRepo()->findFile( $revisionRecord->getPage() );
		if ( !$file ) {
			return false;
		}
		$this->assertDB();
		return $this->db->update(
			'stable_file_points',
			[
				'sfp_file_timestamp' => $this->timestamp( $file->getTimestamp() ),
				'sfp_file_sha1' => $file->getSha1()
			],
			[
				'sfp_page' => $revisionRecord->getPage()->getId(),
				'sfp_revision' => $revisionRecord->getId(),
			],
			__METHOD__
		);
	}

	/**
	 * Try to retrieve the file for the given stable point.
	 *
	 * @param RevisionRecord $revisionRecord
	 * @param stdClass $row
	 *
	 * @return File|null if not applicable
	 * @throws Exception if applicable, but file cannot be found
	 */
	private function maybeGetFile( RevisionRecord $revisionRecord, stdClass $row ): ?File {
		if ( !property_exists( $row, 'sfp_file_timestamp' ) || !$row->sfp_file_timestamp ) {
			return null;
		}
		$file = $this->repoGroup->getLocalRepo()->findFile( $revisionRecord->getPage(), [
			'time' => $row->sfp_file_timestamp,
		] );
		if ( !$file ) {
			return null;
		}
		return $file;
	}

	/**
	 * @param PageIdentity $page
	 * @param string $type
	 * @return string
	 */
	private function makeGlobalCacheKey( PageIdentity $page, string $type ): string {
		$pageKey = [ $page->getWikiId(), $page->getId() ];
		return $this->mainCache->makeKey( 'contentstabilization', $type, ...$pageKey );
	}

	/**
	 * @return void
	 */
	private function assertDB() {
		if ( $this->db === null ) {
			$this->db = $this->loadBalancer->getConnection( DB_REPLICA );
		}
	}
}
