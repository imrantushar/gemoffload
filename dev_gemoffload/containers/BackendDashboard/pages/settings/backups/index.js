import React, { useCallback, useEffect, useState } from 'react';
import { useDispatch } from 'react-redux';
import { __ } from '@wordpress/i18n';
import GOSAlert from '@GOSComponents/GOSAlert';
import { useQuery, notify } from '@GOSUtils/helper';
import BackupList from './BackupList';
import RestorePanel from './RestorePanel';
import Destinations from './Destinations';
import Options from './Options';
import { request } from './shared';

const VIEWS = [
	[ 'backups', __( 'Backups', 'gemoffload' ) ],
	[ 'destinations', __( 'Destinations', 'gemoffload' ) ],
	[ 'options', __( 'Schedule and security', 'gemoffload' ) ],
];

/**
 * Backups have their own saving: every change here goes to the backup
 * endpoints, not the main settings form.
 */
const BackupsTab = () => {
	const dispatch = useDispatch();
	const query = useQuery();
	const [ data, setData ] = useState( null );
	const [ failed, setFailed ] = useState( false );
	const [ view, setView ] = useState( query.get( 'oauth' ) ? 'destinations' : 'backups' );

	const load = useCallback( async () => {
		const res = await request( dispatch, 'get', 'backups' );
		if ( res ) {
			setData( res );
		} else {
			setFailed( true );
		}
	}, [ dispatch ] );

	useEffect( () => {
		load();
		if ( query.get( 'oauth' ) ) {
			const ok = 'connected' === query.get( 'oauth' );
			notify( dispatch, ok ? __( 'Connected.', 'gemoffload' ) : __( 'The connection did not complete. Press Connect again.', 'gemoffload' ), ok ? 'success' : 'error' );
		}
	}, [ load ] );

	// While a backup runs, this screen drives it; cron does the same if it is closed.
	const running = data?.running;
	useEffect( () => {
		if ( ! running ) {
			return undefined;
		}
		const id = setTimeout( async () => {
			const res = await request( dispatch, 'post', 'backups/step' );
			setData( ( d ) => res || { ...d } );
		}, 1500 );
		return () => clearTimeout( id );
	}, [ data ] );

	if ( ! data ) {
		return failed ? (
			<GOSAlert type="warning">{ __( 'Backups can only be managed by an administrator with full access (a super admin on a network).', 'gemoffload' ) }</GOSAlert>
		) : (
			<div className="gemoffload-skeleton h-[320px]" />
		);
	}

	const props = { data, setData, reload: load, dispatch, goTo: setView };

	return (
		<div className="flex flex-col gap-6">
			<RestorePanel { ...props } />
			{ data.blocker && ! data.restore && <GOSAlert type="warning">{ data.blocker }</GOSAlert> }
			{ 'exposed' === data.exposure?.state && (
				<GOSAlert type="warning" title={ __( 'Backup files can be opened from the web', 'gemoffload' ) }>
					<p>{ __( 'Your web server hands out the files in:', 'gemoffload' ) }</p>
					<ul>
						{ data.exposure.folders.map( ( folder ) => (
							<li key={ folder }><code>{ folder }</code></li>
						) ) }
					</ul>
					<p>
						{ __( 'The rule that blocks this works on Apache and IIS. nginx ignores it, so only the folder name keeps your backups private. Move the folder outside the website with define( \'GEMOFFLOAD_BACKUP_DIR\', \'/path/outside/the/website\' ); in wp-config.php, or block it in your server settings, and turn on encryption.', 'gemoffload' ) }
					</p>
				</GOSAlert>
			) }
			{ data.handled_by && (
				<GOSAlert type="info">
					{ data.handled_by } { __( 'handles scheduled backups, so schedules here are paused. Manual backups still work.', 'gemoffload' ) }
				</GOSAlert>
			) }

			<div className="gemoffload-tabs flex gap-1 border-b border-[var(--gemoffload-border-color)]">
				{ VIEWS.map( ( [ key, label ] ) => (
					<button
						key={ key }
						type="button"
						onClick={ () => setView( key ) }
						className={ `-mb-px border-0 border-b-2 border-solid bg-transparent px-3 py-2 text-[14px] font-medium ${
							view === key ? 'border-[var(--gemoffload-primary)] text-[var(--gemoffload-primary)]' : 'border-transparent text-[var(--gemoffload-font-secondary-color)]'
						}` }
					>
						{ label }
					</button>
				) ) }
			</div>

			{ view === 'backups' && <BackupList { ...props } /> }
			{ view === 'destinations' && <Destinations { ...props } /> }
			{ view === 'options' && <Options { ...props } /> }
		</div>
	);
};

export default BackupsTab;
