<?php
/**
 * Script to remove unused properties from database
 */

$IP = getenv( 'MW_INSTALL_PATH' );
if ( $IP === false ) {
	$IP = __DIR__ . '/../../..';
}

require_once "$IP/maintenance/Maintenance.php";

class RemoveUnusedProperty extends Maintenance {
	
	public function __construct() {
		parent::__construct();
		$this->addDescription( 'Remove unused property from database' );
		$this->addOption( 'property', 'Property name to remove (e.g., ___SHAREDIMAGE)', true, true );
		$this->addOption( 'dry-run', 'Dry run mode' );
		$this->addOption( 'force', 'Force removal even if property has records' );
	}
	
	public function execute() {
		$propertyName = $this->getOption( 'property' );
		$dryRun = $this->hasOption( 'dry-run' );
		$force = $this->hasOption( 'force' );
		
		if ( !$propertyName ) {
			$this->error( "ERROR: Property name is required. Use --property=___SHAREDIMAGE\n" );
			return;
		}
		
		$db = wfGetDB( DB_REPLICA );
		
		// Check if property exists
		$propId = $db->selectField(
			'smw_object_ids',
			'smw_id',
			[
				'smw_title' => $propertyName,
				'smw_namespace' => SMW_NS_PROPERTY
			],
			__METHOD__
		);
		
		if ( !$propId ) {
			$this->output( "Property $propertyName not found in database.\n" );
			return;
		}
		
		$this->output( "=== Removing Property: $propertyName ===\n\n" );
		$this->output( "Property ID: $propId\n" );
		
		// Check usage
		$recordCount = $db->selectField(
			'smw_di_wikipage',
			'COUNT(*)',
			[ 'p_id' => $propId ],
			__METHOD__
		);
		
		$this->output( "Records in smw_di_wikipage: $recordCount\n" );
		
		if ( $recordCount > 0 && !$force ) {
			$this->error( "ERROR: Property has $recordCount records. Use --force to remove anyway.\n" );
			return;
		}
		
		if ( $dryRun ) {
			$this->output( "\n=== DRY RUN MODE ===\n" );
			$this->output( "Would remove:\n" );
			$this->output( "  - Property from smw_object_ids (ID: $propId)\n" );
			if ( $recordCount > 0 ) {
				$this->output( "  - $recordCount records from smw_di_wikipage\n" );
			}
			$this->output( "\nRun without --dry-run to perform actual removal.\n" );
			return;
		}
		
		// Remove data
		$db = wfGetDB( DB_PRIMARY );
		
		$this->output( "\nRemoving property...\n" );
		
		// Remove records from data tables
		if ( $recordCount > 0 ) {
			$db->delete(
				'smw_di_wikipage',
				[ 'p_id' => $propId ],
				__METHOD__
			);
			$this->output( "  Removed $recordCount records from smw_di_wikipage\n" );
		}
		
		// Remove from smw_object_ids
		$db->delete(
			'smw_object_ids',
			[ 'smw_id' => $propId ],
			__METHOD__
		);
		$this->output( "  Removed property from smw_object_ids\n" );
		
		// Remove statistics if exists
		$db->delete(
			'smw_prop_stats',
			[ 'p_id' => $propId ],
			__METHOD__
		);
		
		$this->output( "\nProperty $propertyName successfully removed!\n" );
		$this->output( "You may need to clear SMW cache: php maintenance/run.php rebuildData.php\n" );
	}
}

$maintClass = RemoveUnusedProperty::class;
require_once RUN_MAINTENANCE_IF_MAIN;
