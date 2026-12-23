import { addFilter } from '@wordpress/hooks';
import CloudStorage from './CloudStorage';
import './styles.scss';

/**
 * Each product lists a Cloud storage tab in its settings whether or not
 * GemOffload is active (like Custom Fields). When it is, this replaces the
 * tab's install prompt with the real settings.
 */
addFilter( 'academy.settings.cloudStorage', 'gemoffload/cloud-storage', () => <CloudStorage product="Academy LMS" name="Academy" /> );
addFilter( 'storeengine.settings.cloud_storage', 'gemoffload/cloud-storage', () => <CloudStorage product="StoreEngine" name="StoreEngine" /> );
addFilter( 'zencommunity.settings.cloud_storage', 'gemoffload/cloud-storage', () => <CloudStorage product="ZenCommunity" name="ZenCommunity" /> );
addFilter( 'gemboards.settings.cloudStorage', 'gemoffload/cloud-storage', () => <CloudStorage product="GemBoards" name="GemBoards" /> );
addFilter( 'ablocks.settings.cloudStorage', 'gemoffload/cloud-storage', () => <CloudStorage product="aBlocks" name="aBlocks" /> );
addFilter( 'zaplane.settings.cloudStorage', 'gemoffload/cloud-storage', () => <CloudStorage product="Zaplane" name="Zaplane" /> );
