import React, { useCallback, useEffect, useState } from 'react';
import { useDispatch } from 'react-redux';
import { Download, ExternalLink, Loader2, Power } from 'lucide-react';
import { __, sprintf } from '@wordpress/i18n';
import { API, namespace, errorMessage, notify } from '@GOSUtils/helper';
import { ProductRow } from './ProductRow';
import { slug } from './common';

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
	// A product may need a second plugin: name it when it is not the product itself.
	const other = row.label !== row.product;
	if ( 'inactive' === row.state ) {
		/* translators: %s: plugin name */
		return other ? sprintf( __( '%s is installed but not active.', 'gemoffload' ), row.label ) : __( 'Installed, not active', 'gemoffload' );
	}
	/* translators: %s: plugin name */
	return other ? sprintf( __( '%s is not installed.', 'gemoffload' ), row.label ) : __( 'Not installed', 'gemoffload' );
};

/** A built-in product that is not in use yet, with the one step it needs next. */
const PendingProduct = ( { row, busy, isDirty, onRun } ) => {
	const working = busy === row.product;
	// Both change what this screen lists, which would drop unsaved switches.
	const blocked = !! busy || isDirty;
	const hint = isDirty ? __( 'Save your changes first.', 'gemoffload' ) : undefined;
	const button = ( action, Icon, label ) => (
		<button type="button" className="gemoffload-btn gemoffload-btn--sm gemoffload-btn--outline min-w-[104px]" disabled={ blocked } title={ hint } onClick={ () => onRun( row, action ) }>
			{ working ? <Loader2 size={ 14 } className="gemoffload-spin" /> : <Icon size={ 14 } /> }
			{ label }
		</button>
	);

	// Plugins by other makers get a placeholder only: GemOffload doesn't install or
	// activate them. Once one is active it moves up, with its own switch.
	let action = null;
	if ( row.third_party ) {
		action = null;
	} else if ( 'inactive' === row.state && row.can_activate ) {
		action = button( 'activate', Power, working ? __( 'Activating…', 'gemoffload' ) : __( 'Activate', 'gemoffload' ) );
	} else if ( 'missing' === row.state && row.can_install ) {
		action = button( 'install', Download, working ? __( 'Installing…', 'gemoffload' ) : __( 'Install', 'gemoffload' ) );
	} else if ( 'missing' === row.state ) {
		// Not on WordPress.org right now, or this person may not install plugins.
		action = (
			<a className="gemoffload-btn gemoffload-btn--sm gemoffload-btn--outline min-w-[104px]" href={ row.url } target="_blank" rel="noopener noreferrer">
				<ExternalLink size={ 14 } />
				{ __( 'Get plugin', 'gemoffload' ) }
			</a>
		);
	}

	return <ProductRow id={ `product-${ slug( row.product ) }` } icon={ row.product } title={ row.product } builtIn={ ! row.third_party } thirdParty={ !! row.third_party } muted summary={ summaryOf( row ) } aside={ action } />;
};

export default PendingProduct;
