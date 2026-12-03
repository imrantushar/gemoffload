import React, { useCallback, useEffect, useState } from 'react';
import { useDispatch } from 'react-redux';
import { Download, ExternalLink, Loader2, Power } from 'lucide-react';
import { __, sprintf } from '@wordpress/i18n';
import { API, namespace, errorMessage, notify } from '@GOSUtils/helper';
import { slug } from './common';

export const BuiltIn = () => (
	<span className="rounded-full bg-[var(--gemoffload-secondary-color)] px-2 py-0.5 text-[11px] font-medium text-[var(--gemoffload-font-secondary-color)]">
		{ __( 'Built in', 'gemoffload' ) }
	</span>
);

/**
 * The built-in products and what each still needs. Installing and activating
 * go through WordPress's own plugins endpoint, with its own permission checks.
 */
export const useProducts = ( onChanged ) => {
	const dispatch = useDispatch();
	const [ catalog, setCatalog ] = useState( [] );
	const [ busy, setBusy ] = useState( '' );

	const load = useCallback( async () => {
		try {
			const res = await API.get( `${ namespace }products` );
			setCatalog( Array.isArray( res.data ) ? res.data : [] );
		} catch ( e ) {
			notify( dispatch, errorMessage( e ), 'error' );
		}
	}, [ dispatch ] );

	useEffect( () => {
		load();
	}, [ load ] );

	const run = async ( row, action ) => {
		setBusy( row.product );
		try {
			if ( 'install' === action ) {
				await API.post( 'wp/v2/plugins', { slug: row.slug, status: 'inactive' } );
				/* translators: %s: plugin name */
				notify( dispatch, sprintf( __( '%s is installed. Activate it to use it with GemOffload.', 'gemoffload' ), row.label ), 'success' );
			} else {
				await API.post( `wp/v2/plugins/${ row.plugin }`, { status: 'active' } );
				/* translators: %s: plugin name */
				notify( dispatch, sprintf( __( '%s is active.', 'gemoffload' ), row.label ), 'success' );
				onChanged();
			}
		} catch ( e ) {
			notify( dispatch, errorMessage( e ), 'error' );
		}
		await load();
		setBusy( '' );
	};

	return { catalog, run, busy };
};

const summaryOf = ( row ) => {
	if ( 'active' === row.state ) {
		return __( 'Active, but this version has nothing GemOffload can use. Update it.', 'gemoffload' );
	}
	if ( 'inactive' === row.state ) {
		/* translators: %s: plugin name */
		return sprintf( __( '%s is installed but not active.', 'gemoffload' ), row.label );
	}
	/* translators: %s: plugin name */
	return sprintf( __( '%s is not installed.', 'gemoffload' ), row.label );
};

/** A built-in product that is not in use yet, with the one step it needs next. */
const PendingProduct = ( { row, busy, isDirty, onRun } ) => {
	const working = busy === row.product;
	// Both change what this screen lists, which would drop unsaved switches.
	const blocked = !! busy || isDirty;
	const hint = isDirty ? __( 'Save your changes first.', 'gemoffload' ) : undefined;
	const button = ( action, Icon, label ) => (
		<button type="button" className="gemoffload-btn gemoffload-btn--sm gemoffload-btn--primary" disabled={ blocked } title={ hint } onClick={ () => onRun( row, action ) }>
			{ working ? <Loader2 size={ 14 } className="gemoffload-spin" /> : <Icon size={ 14 } /> }
			{ label }
		</button>
	);

	let action = null;
	if ( 'inactive' === row.state && row.can_activate ) {
		action = button( 'activate', Power, working ? __( 'Activating…', 'gemoffload' ) : __( 'Activate', 'gemoffload' ) );
	} else if ( 'missing' === row.state && row.can_install ) {
		action = button( 'install', Download, working ? __( 'Installing…', 'gemoffload' ) : __( 'Install', 'gemoffload' ) );
	} else if ( 'missing' === row.state ) {
		// Not on WordPress.org right now, or this person may not install plugins.
		action = (
			<a className="gemoffload-btn gemoffload-btn--sm" href={ row.url } target="_blank" rel="noopener noreferrer">
				<ExternalLink size={ 14 } />
				{ __( 'Get plugin', 'gemoffload' ) }
			</a>
		);
	}

	return (
		<div className="gemoffload-group" id={ `gos-setting-product-${ slug( row.product ) }` }>
			<div className="gemoffload-setting-card is-flush">
				<div className="flex items-center justify-between gap-4 px-6 py-4">
					<div className="flex min-w-0 flex-1 items-center gap-3">
						<span className="w-[18px] shrink-0" aria-hidden="true" />
						<span className="min-w-0">
							<span className="flex flex-wrap items-center gap-2 text-[15px] font-semibold">
								{ row.product }
								<BuiltIn />
							</span>
							<span className="block text-[13px] text-[var(--gemoffload-font-secondary-color)]">{ summaryOf( row ) }</span>
						</span>
					</div>
					<div className="shrink-0">{ action }</div>
				</div>
			</div>
		</div>
	);
};

export default PendingProduct;
