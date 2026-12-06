import { addFilter } from '@wordpress/hooks';
import CloudStorage from './CloudStorage';
import './styles.scss';

/**
 * Academy lists a Cloud storage tab in its settings whether or not GemOffload
 * is active (like Custom Fields). When it is, this replaces the tab's install
 * prompt with the real settings.
 */
addFilter( 'academy.settings.cloudStorage', 'gemoffload/cloud-storage', () => <CloudStorage /> );
