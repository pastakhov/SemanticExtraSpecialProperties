<?php
/**
 * Maintenance script to migrate ___PAGEIMAGE property to ___PAGEIMG
 * 
 * Usage (from MediaWiki root):
 *   php extensions/SemanticExtraSpecialProperties/maintenance/migratePageImageProperty.php --dry-run
 *   php extensions/SemanticExtraSpecialProperties/maintenance/migratePageImageProperty.php
 *   php extensions/SemanticExtraSpecialProperties/maintenance/migratePageImageProperty.php --batch-size=50
 * 
 * Or from extension directory:
 *   cd extensions/SemanticExtraSpecialProperties
 *   php maintenance/migratePageImageProperty.php --dry-run
 * 
 * @file
 * @ingroup Maintenance
 * @ingroup SemanticExtraSpecialProperties
 */

$IP = getenv( 'MW_INSTALL_PATH' );
if ( $IP === false ) {
	$IP = __DIR__ . '/../../..';
}

require_once "$IP/maintenance/Maintenance.php";

use SMW\StoreFactory;
use SMW\DIProperty;
use SMW\DIWikiPage;
use SMW\SemanticData;

/**
 * @author Pavel Astakhov
 */
class MigratePageImageProperty extends Maintenance {

	private $store;
	private $oldPropId;
	private $newPropId;
	private $migrated = 0;
	private $errors = 0;
	private $skipped = 0;

	public function __construct() {
		parent::__construct();
		$this->addDescription( 'Migrate ___PAGEIMAGE property to ___PAGEIMG' );
		$this->addOption( 'dry-run', 'Perform a dry run without making changes' );
		$this->addOption( 'batch-size', 'Number of pages to process in one batch (default: 100)', false, true );
		$this->requireExtension( 'SemanticMediaWiki' );
	}

	public function execute() {
		$this->store = StoreFactory::getStore();

		$dryRun = $this->hasOption( 'dry-run' );
		$batchSize = (int)$this->getOption( 'batch-size', 100 );

		if ( $dryRun ) {
			$this->output( "=== DRY RUN MODE - No changes will be made ===\n\n" );
		}

		$this->output( "Starting migration from ___PAGEIMAGE to ___PAGEIMG...\n" );
		$this->output( "Batch size: $batchSize\n\n" );

		// Check if old property exists in database
		$oldPropId = $this->getPropertyId( '___PAGEIMAGE' );
		if ( !$oldPropId ) {
			$this->output( "Property ___PAGEIMAGE not found in the database. Nothing to migrate.\n" );
			$this->output( "This is normal if you've already migrated or never used the old property.\n" );
			return;
		}

		// Check if new property exists
		$newPropId = $this->getPropertyId( '___PAGEIMG' );
		if ( !$newPropId ) {
			$this->output( "WARNING: Property ___PAGEIMG not found in the database.\n" );
			$this->output( "This is normal if the property hasn't been used yet.\n" );
			$this->output( "The property will be registered automatically when first used.\n" );
			$this->output( "Continuing with migration...\n\n" );
		}

		$this->output( "Found property IDs:\n" );
		$this->output( "  ___PAGEIMAGE: $oldPropId\n" );
		if ( $newPropId ) {
			$this->output( "  ___PAGEIMG: $newPropId\n\n" );
		} else {
			$this->output( "  ___PAGEIMG: (will be created automatically)\n\n" );
		}

		// Save property IDs for use in migration methods
		$this->oldPropId = $oldPropId;
		$this->newPropId = $newPropId;
		
		// Work directly with database, without creating property objects
		// This allows bypassing predefined property validation issues
		// Properties will be created automatically when used via Store API

		// Get all subjects with ___PAGEIMAGE via direct database access
		$subjects = $this->getSubjectsWithProperty( '___PAGEIMAGE' );

		$total = count( $subjects );
		$this->output( "Found $total subjects with ___PAGEIMAGE property\n\n" );

		if ( $total === 0 ) {
			$this->output( "No data to migrate.\n" );
			return;
		}

		// Process in batches
		$batches = array_chunk( $subjects, $batchSize );
		$batchNum = 0;

		foreach ( $batches as $batch ) {
			$batchNum++;
			$this->output( "Processing batch $batchNum/" . count( $batches ) . " (" . count( $batch ) . " pages)...\n" );

			foreach ( $batch as $subject ) {
				try {
					$result = $this->migrateSubject( $subject, $dryRun );
					if ( $result === 'migrated' ) {
						$this->migrated++;
					} elseif ( $result === 'skipped' ) {
						$this->skipped++;
					}
				} catch ( \Exception $e ) {
					$this->error( "Error migrating subject {$subject->getDBkey()}: " . $e->getMessage() . "\n" );
					$this->errors++;
				}
			}

			// Show progress
			$processed = $this->migrated + $this->errors + $this->skipped;
			$this->output( "  Progress: $processed/$total (migrated: {$this->migrated}, errors: {$this->errors}, skipped: {$this->skipped})\n\n" );
		}

		$this->output( "\n=== Migration Summary ===\n" );
		$this->output( "Total subjects processed: $total\n" );
		$this->output( "Successfully migrated: {$this->migrated}\n" );
		$this->output( "Errors: {$this->errors}\n" );
		$this->output( "Skipped: {$this->skipped}\n" );

		if ( $dryRun ) {
			$this->output( "\nThis was a DRY RUN. No changes were made.\n" );
			$this->output( "Run without --dry-run to perform actual migration.\n" );
		} else {
			$this->output( "\nMigration completed!\n" );
			$this->output( "Please verify the results and update templates/queries that use ___PAGEIMAGE.\n" );
		}
	}

	/**
	 * Get property ID from database
	 */
	private function getPropertyId( $propertyName ) {
		$db = wfGetDB( DB_REPLICA );
		$id = $db->selectField(
			'smw_object_ids',
			'smw_id',
			[
				'smw_title' => $propertyName,
				'smw_namespace' => SMW_NS_PROPERTY
			],
			__METHOD__
		);
		return $id ? (int)$id : null;
	}

	/**
	 * Get all subjects with specified property via direct database access
	 * Use database directly as old property may not be registered
	 */
	private function getSubjectsWithProperty( $propertyName ) {
		$subjects = [];
		$db = wfGetDB( DB_REPLICA );

		$propId = $this->getPropertyId( $propertyName );
		if ( !$propId ) {
			return $subjects;
		}

		$this->output( "Querying for subjects with property $propertyName (ID: $propId)...\n" );

		// Get all pages with this property from smw_di_wikipage table
		$res = $db->select(
			[ 'smw_di_wikipage', 'smw_object_ids' ],
			[ 
				'smw_object_ids.smw_id', 
				'smw_object_ids.smw_title', 
				'smw_object_ids.smw_namespace',
				'smw_object_ids.smw_iw',
				'smw_object_ids.smw_subobject'
			],
			[
				'smw_di_wikipage.p_id' => $propId,
				'smw_di_wikipage.s_id = smw_object_ids.smw_id'
			],
			__METHOD__,
			[ 'DISTINCT' ]
		);

		foreach ( $res as $row ) {
			try {
				// Create DIWikiPage directly from database ID
				// Use internal method to create with correct ID
				$title = \Title::makeTitle( $row->smw_namespace, $row->smw_title );
				if ( $title ) {
					$subject = DIWikiPage::newFromTitle( $title );
					if ( $subject ) {
						// Set ID directly via reflection if needed
						// But usually newFromTitle should work correctly
						$subjects[] = $subject;
					}
				}
			} catch ( \Exception $e ) {
				// Skip problematic records
				continue;
			}
		}

		return $subjects;
	}


	/**
	 * Migrate data for one subject
	 * @return string 'migrated', 'skipped' or throws exception on error
	 */
	private function migrateSubject( DIWikiPage $subject, $dryRun ) {
		// Get subject ID from database directly if getId() doesn't work
		$subjectId = $subject->getId();
		if ( !$subjectId ) {
			// Try to get ID from database directly
			$db = wfGetDB( DB_REPLICA );
			$title = $subject->getTitle();
			if ( $title ) {
				$subjectId = $db->selectField(
					'smw_object_ids',
					'smw_id',
					[
						'smw_title' => $title->getDBkey(),
						'smw_namespace' => $title->getNamespace(),
						'smw_iw' => '',
						'smw_subobject' => ''
					],
					__METHOD__
				);
			}
		}
		
		if ( !$subjectId ) {
			$this->output( "  Skipping {$subject->getDBkey()}: no subject ID\n" );
			return 'skipped';
		}

		// Get old property values directly from database
		$oldValues = $this->getPropertyValuesFromDB( $subject, '___PAGEIMAGE' );
		
		if ( empty( $oldValues ) ) {
			$this->output( "  Skipping {$subject->getDBkey()}: no old values found\n" );
			return 'skipped';
		}

		// Check if new property already has values
		$newValues = [];
		if ( $this->newPropId ) {
			$newValues = $this->getPropertyValuesFromDB( $subject, '___PAGEIMG' );
		}
		
		if ( !empty( $newValues ) ) {
			// If new property already has values, skip
			$this->output( "  Skipping {$subject->getDBkey()}: already has ___PAGEIMG values\n" );
			return 'skipped';
		}

		if ( !$dryRun ) {
			// Migrate data directly to database
			$this->migratePropertyInDB( $subject, $oldValues );
		}

		$this->output( "  Migrated: {$subject->getDBkey()} (" . count( $oldValues ) . " value(s))\n" );
		return 'migrated';
	}

	/**
	 * Get property values directly from database
	 */
	private function getPropertyValuesFromDB( DIWikiPage $subject, $propertyName ) {
		$values = [];
		$db = wfGetDB( DB_REPLICA );

		$propId = $this->getPropertyId( $propertyName );
		$subjectId = $subject->getId();
		
		// If getId() doesn't work, get ID from database
		if ( !$subjectId ) {
			$title = $subject->getTitle();
			if ( $title ) {
				$subjectId = $db->selectField(
					'smw_object_ids',
					'smw_id',
					[
						'smw_title' => $title->getDBkey(),
						'smw_namespace' => $title->getNamespace(),
						'smw_iw' => '',
						'smw_subobject' => ''
					],
					__METHOD__
				);
			}
		}
		
		if ( !$propId || !$subjectId ) {
			return $values;
		}

		// Get values from smw_di_wikipage table
		$res = $db->select(
			[ 'smw_di_wikipage', 'smw_object_ids' ],
			[ 
				'smw_object_ids.smw_id',
				'smw_object_ids.smw_title',
				'smw_object_ids.smw_namespace'
			],
			[
				'smw_di_wikipage.p_id' => $propId,
				'smw_di_wikipage.s_id' => $subjectId,
				'smw_di_wikipage.o_id = smw_object_ids.smw_id'
			],
			__METHOD__
		);

		foreach ( $res as $row ) {
			try {
				// Create Title from database data
				$title = \Title::makeTitle( $row->smw_namespace, $row->smw_title );
				if ( $title ) {
					$value = DIWikiPage::newFromTitle( $title );
					if ( $value ) {
						$values[] = $value;
					}
				}
			} catch ( \Exception $e ) {
				continue;
			}
		}

		return $values;
	}

	/**
	 * Migrate property directly to database
	 */
	private function migratePropertyInDB( DIWikiPage $subject, array $values ) {
		$db = wfGetDB( DB_PRIMARY );
		
		// Get subjectId
		$subjectId = $subject->getId();
		if ( !$subjectId ) {
			$title = $subject->getTitle();
			if ( $title ) {
				$subjectId = $db->selectField(
					'smw_object_ids',
					'smw_id',
					[
						'smw_title' => $title->getDBkey(),
						'smw_namespace' => $title->getNamespace(),
						'smw_iw' => '',
						'smw_subobject' => ''
					],
					__METHOD__
				);
			}
		}

		if ( !$subjectId || empty( $values ) ) {
			$this->output( "  Warning: Cannot migrate - subjectId: " . ( $subjectId ?: 'null' ) . ", values count: " . count( $values ) . "\n" );
			return;
		}

		// Get or create new property ID
		if ( !$this->newPropId ) {
			// Check if property was created in another transaction
			$this->newPropId = $this->getPropertyId( '___PAGEIMG' );
			
			if ( !$this->newPropId ) {
				// Create entry for new property in smw_object_ids
				$db->insert(
					'smw_object_ids',
					[
						'smw_title' => '___PAGEIMG',
						'smw_namespace' => SMW_NS_PROPERTY,
						'smw_iw' => '',
						'smw_subobject' => '',
						'smw_sortkey' => '___PAGEIMG',
						'smw_sort' => '',
						'smw_proptable_hash' => '',
						'smw_hash' => '',
						'smw_rev' => 0,
						'smw_touched' => $db->timestamp()
					],
					__METHOD__
				);
				$this->newPropId = $db->insertId();
				$this->output( "  Created new property ___PAGEIMG with ID: {$this->newPropId}\n" );
			}
		}

		// Copy values from old property to new
		foreach ( $values as $value ) {
			$valueId = $value->getId();
			if ( !$valueId ) {
				continue;
			}

			// Check if this value already exists for new property
			$exists = $db->selectField(
				'smw_di_wikipage',
				'o_id',
				[
					's_id' => $subjectId,
					'p_id' => $this->newPropId,
					'o_id' => $valueId
				],
				__METHOD__
			);

			if ( !$exists ) {
				// Add value for new property
				$db->insert(
					'smw_di_wikipage',
					[
						's_id' => $subjectId,
						'p_id' => $this->newPropId,
						'o_id' => $valueId
					],
					__METHOD__
				);
			}
		}

		// Remove old property values
		$db->delete(
			'smw_di_wikipage',
			[
				's_id' => $subjectId,
				'p_id' => $this->oldPropId
			],
			__METHOD__
		);

		// Update semanticData via Store to sync cache
		try {
			$semanticData = $this->store->getSemanticData( $subject );
			$newProperty = new DIProperty( '___PAGEIMG', false );
			foreach ( $values as $value ) {
				$semanticData->addPropertyObjectValue( $newProperty, $value );
			}
			$this->store->updateData( $semanticData );
		} catch ( \Exception $e ) {
			// Ignore errors when updating via Store - data is already in database
			$this->output( "  Warning: Could not update SMW cache: " . $e->getMessage() . "\n" );
		}
	}
}

$maintClass = MigratePageImageProperty::class;
require_once RUN_MAINTENANCE_IF_MAIN;
