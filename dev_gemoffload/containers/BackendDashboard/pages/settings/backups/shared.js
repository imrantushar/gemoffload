import React from 'react';
import { __ } from '@wordpress/i18n';
import { API, namespace, errorMessage, notify } from '@GOSUtils/helper';

export const PARTS = {
	database: __( 'Database', 'gemoffload' ),
	plugins: __( 'Plugins', 'gemoffload' ),
	themes: __( 'Themes', 'gemoffload' ),
	uploads: __( 'Uploads', 'gemoffload' ),
	others: __( 'Other wp-content files', 'gemoffload' ),
	core: __( 'WordPress core files', 'gemoffload' ),
	config: __( 'wp-config.php and .htaccess', 'gemoffload' ),
	documents: __( 'Point-of-sale customer documents', 'gemoffload' ),
};

/** Parts that hold secrets or identity papers, and so need encryption. */
export const SEALED = [ 'config', 'documents' ];

/** The parts to offer: customer documents only where there are some, or one is already chosen. */
export const offeredParts = ( data, chosen ) => Object.entries( PARTS ).filter( ( [ key ] ) => 'documents' !== key || data.documents > 0 || chosen.includes( key ) );

export const PHASES = {
	database: __( 'Exporting the database', 'gemoffload' ),
	scan: __( 'Listing files', 'gemoffload' ),
	archive: __( 'Packing files', 'gemoffload' ),
	seal: __( 'Encrypting and checksumming', 'gemoffload' ),
	upload: __( 'Uploading', 'gemoffload' ),
	finalize: __( 'Finishing', 'gemoffload' ),
};

export const RESTORE_PHASES = {
	fetch: __( 'Downloading the backup', 'gemoffload' ),
	open: __( 'Decrypting', 'gemoffload' ),
	inspect: __( 'Checking every file', 'gemoffload' ),
	safety: __( 'Backing up the current database', 'gemoffload' ),
	database: __( 'Loading the database', 'gemoffload' ),
	rewrite: __( 'Updating addresses', 'gemoffload' ),
	extract: __( 'Unpacking files', 'gemoffload' ),
	apply: __( 'Putting everything in place', 'gemoffload' ),
};

/** Run one request, showing its error. Returns the data, or null. */
export const request = async ( dispatch, method, path, data ) => {
	try {
		const res = await API.request( { method, url: namespace + path, ...( method === 'get' ? { params: data } : { data } ) } );
		return res.data;
	} catch ( e ) {
		notify( dispatch, errorMessage( e ), 'error' );
		return null;
	}
};

export const Check = ( { checked, onChange, children, disabled } ) => (
	<label className="flex cursor-pointer items-start gap-2 text-[13px] text-[var(--gemoffload-font-color)]">
		<input type="checkbox" checked={ !! checked } disabled={ disabled } onChange={ ( e ) => onChange( e.target.checked ) } className="mt-[2px]" />
		<span>{ children }</span>
	</label>
);

export const toggleIn = ( list, value, on ) => ( on ? [ ...new Set( [ ...list, value ] ) ] : list.filter( ( v ) => v !== value ) );

export const Card = ( { children, className = '' } ) => (
	<div className={ `rounded-[8px] border border-[var(--gemoffload-border-color)] p-4 ${ className }` }>{ children }</div>
);
