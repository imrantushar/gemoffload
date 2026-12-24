import React, { useEffect, useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { Loader2 } from 'lucide-react';
import GOSAlert from '@GOSComponents/GOSAlert';
import { RESTORE_PHASES, request } from './shared';

const KEY = 'gemoffloadRestore';

export const startRestore = async ( dispatch, setData, data, body ) => {
	const res = await request( dispatch, 'post', 'restore/start', body );
	if ( ! res ) {
		return;
	}
	window.sessionStorage.setItem( KEY, JSON.stringify( { token: res.token, url: data.restore_url } ) );
	setData( { ...data, restore: { id: body.id, status: 'running', phase: 'fetch', verify: !! body.verify, warnings: [], progress: { file: 0, files: 0 } } } );
};

const saved = () => {
	try {
		return JSON.parse( window.sessionStorage.getItem( KEY ) );
	} catch ( e ) {
		return null;
	}
};

/**
 * Drives a restore with its one-time token. Plain fetch without cookies or a
 * nonce: restoring the users table signs everyone out.
 */
const RestorePanel = ( { data, setData, reload, dispatch } ) => {
	const restore = data.restore;
	const [ trouble, setTrouble ] = useState( '' );
	const [ tick, setTick ] = useState( 0 );
	const session = saved();
	const running = 'running' === restore?.status;

	useEffect( () => {
		if ( ! running || ! session ) {
			return undefined;
		}
		const warn = ( e ) => {
			e.preventDefault();
			e.returnValue = '';
		};
		if ( ! restore.verify ) {
			window.addEventListener( 'beforeunload', warn );
		}
		let stopped = false;
		const id = setTimeout( async () => {
			try {
				const res = await window.fetch( session.url + 'step', { method: 'POST', credentials: 'omit', headers: { 'X-GemOffload-Restore': session.token } } );
				const body = await res.json();
				if ( ! res.ok ) {
					throw new Error( body.message || res.statusText );
				}
				if ( ! stopped ) {
					setTrouble( '' );
					setData( ( d ) => ( { ...d, restore: body.restore } ) );
				}
			} catch ( e ) {
				setTrouble( e.message );
			}
			setTick( ( t ) => t + 1 );
		}, trouble ? 5000 : 700 );
		return () => {
			stopped = true;
			clearTimeout( id );
			window.removeEventListener( 'beforeunload', warn );
		};
	}, [ running, tick ] );

	if ( ! restore ) {
		return null;
	}

	const dismiss = async () => {
		window.sessionStorage.removeItem( KEY );
		const res = await request( dispatch, 'post', 'restore/dismiss' );
		if ( res ) {
			setData( res );
		}
	};
	const button = ( label, onClick ) => (
		<button type="button" className="gemoffload-btn gemoffload-btn--sm gemoffload-btn--outline" onClick={ onClick }>{ label }</button>
	);

	if ( running ) {
		return (
			<GOSAlert
				type="info"
				title={ restore.verify ? __( 'Verifying a backup', 'gemoffload' ) : __( 'Restoring. Keep this tab open.', 'gemoffload' ) }
				action={ 'apply' !== restore.phase && button( __( 'Stop', 'gemoffload' ), dismiss ) }
			>
				<div className="flex items-center gap-2">
					<Loader2 size={ 14 } className="gemoffload-spin" />
					{ RESTORE_PHASES[ restore.phase ] || restore.phase }
					{ restore.progress.files > 0 && [ 'fetch', 'open', 'inspect' ].includes( restore.phase ) && ` (${ sprintf( /* translators: 1: file, 2: files */ __( 'file %1$d of %2$d', 'gemoffload' ), restore.progress.file, restore.progress.files ) })` }
				</div>
				{ ! session && <div className="mt-1">{ __( 'It was started elsewhere (another tab or WP-CLI).', 'gemoffload' ) }</div> }
				{ trouble && <div className="mt-1">{ sprintf( /* translators: %s: error */ __( 'Retrying: %s', 'gemoffload' ), trouble ) }</div> }
			</GOSAlert>
		);
	}

	return (
		<GOSAlert
			type={ 'done' === restore.status ? 'success' : 'error' }
			title={ restore.message }
			action={
				<div className="flex gap-2">
					{ 'done' === restore.status && ! restore.verify && button( __( 'Reload', 'gemoffload' ), () => window.location.reload() ) }
					{ button( __( 'Dismiss', 'gemoffload' ), () => dismiss().then( reload ) ) }
				</div>
			}
		>
			{ restore.warnings?.map( ( w ) => <div key={ w }>{ w }</div> ) }
		</GOSAlert>
	);
};

export default RestorePanel;
