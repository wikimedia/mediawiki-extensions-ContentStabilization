<?php

namespace MediaWiki\Extension\ContentStabilization\Migration;

use MediaWiki\Maintenance\LoggedUpdateMaintenance;

$IP = getenv( 'MW_INSTALL_PATH' );
if ( $IP === false ) {
	$IP = dirname( __DIR__, 4 );
}
require_once "$IP/maintenance/Maintenance.php";

class PopulateStablePointsActor extends LoggedUpdateMaintenance {

	public function __construct() {
		parent::__construct();
		$this->addDescription( 'Populates stable_points.sp_actor from stable_points.sp_user' );
		$this->setBatchSize( 100 );
		$this->requireExtension( 'ContentStabilization' );
	}

	/**
	 * @return string
	 */
	protected function getUpdateKey() {
		return 'ContentStabilization-' . __CLASS__;
	}

	/**
	 * @return bool
	 */
	protected function doDBUpdates() {
		$dbw = $this->getPrimaryDB();
		if ( !$dbw->fieldExists( 'stable_points', 'sp_actor', __METHOD__ ) ) {
			$this->output( "Field stable_points.sp_actor does not exist, run update.php first\n" );
			return false;
		}
		$userIdentityLookup = $this->getServiceContainer()->getUserIdentityLookup();
		$actorNormalization = $this->getServiceContainer()->getActorNormalization();

		$updated = 0;
		$unknown = 0;
		$lastUserId = 0;
		while ( true ) {
			$userIds = $dbw->newSelectQueryBuilder()
				->select( 'sp_user' )
				->distinct()
				->from( 'stable_points' )
				->where( [
					'sp_actor' => 0,
					$dbw->expr( 'sp_user', '>', $lastUserId ),
				] )
				->orderBy( 'sp_user' )
				->limit( $this->getBatchSize() )
				->caller( __METHOD__ )
				->fetchFieldValues();
			if ( !$userIds ) {
				break;
			}
			foreach ( $userIds as $userId ) {
				$lastUserId = (int)$userId;
				$user = $userIdentityLookup->getUserIdentityByUserId( $lastUserId );
				if ( !$user ) {
					$this->output( "User with ID $lastUserId does not exist, skipping\n" );
					$unknown++;
					continue;
				}
				$actorId = $actorNormalization->acquireActorId( $user, $dbw );
				$dbw->newUpdateQueryBuilder()
					->update( 'stable_points' )
					->set( [ 'sp_actor' => $actorId ] )
					->where( [ 'sp_user' => $lastUserId, 'sp_actor' => 0 ] )
					->caller( __METHOD__ )
					->execute();
				$updated += $dbw->affectedRows();
			}
			$this->waitForReplication();
		}

		$this->output( "Populated sp_actor for $updated rows, $unknown unknown user IDs skipped\n" );
		return true;
	}
}

$maintClass = PopulateStablePointsActor::class;
require_once RUN_MAINTENANCE_IF_MAIN;
