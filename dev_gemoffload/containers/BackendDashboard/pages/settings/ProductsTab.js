import React, { useEffect, useState } from 'react';
import { useDispatch } from 'react-redux';
import { __, sprintf } from '@wordpress/i18n';
import GOSToggle from '@GOSComponents/GOSToggle';
import GOSAlert from '@GOSComponents/GOSAlert';
import BackupNotice from '@GOSComponents/BackupNotice';
import StatusPill from '@GOSComponents/StatusPill';
import { getSettings } from '@GOSRedux/Slices/settingSlice/settingSlice';
import DeveloperGuide from './DeveloperGuide';
import PendingProduct, { useProducts } from './PendingProduct';
import { ProductRow, ProductSection } from './ProductRow';
import { SettingRow, slug } from './common';

// PHP sends an empty map as [].
const asMap = ( value ) => ( value && ! Array.isArray( value ) ? value : {} );

const OWN = 'GemOffload';

/**
 * The switches inside one product's row: a context's kinds, or, for a product with
 * several contexts, the contexts themselves.
 */
const rowsFor = ( contexts, overrides ) =>
	contexts.flatMap( ( context ) => {
		const o = overrides[ context.key ] || {};
		const enabled = o.enabled ?? context.enabled;
		const kinds = Object.entries( asMap( context.kinds ) );

		if ( kinds.length ) {
			return kinds.map( ( [ kind, info ] ) => ( {
				id: `${ context.key }:${ kind }`,
				context,
				kind,
				label: info.label,
				description: info.description,
				on: enabled && ( asMap( o.kinds )[ kind ] ?? info.enabled ?? true ),
			} ) );
		}
		return [ { id: context.key, context, label: context.label, description: context.description, on: enabled } ];
	} );

const Bucket = ( { visibility } ) => (
	<StatusPill status={ visibility === 'private' ? 'warning' : 'ok' } label={ visibility === 'private' ? __( 'Private bucket', 'gemoffload' ) : __( 'Public bucket', 'gemoffload' ) } />
);

/**
 * The products that store files through GemOffload, each with a main switch and
 * its own kinds of file; then the built-in ones not in use yet.
 */
const ProductsTab = ( { form, meta, setSetting, isDirty, onOpenBackups, jumpTo } ) => {
	const dispatch = useDispatch();
	const { catalog, run, busy } = useProducts( () => dispatch( getSettings() ) );
	// Every plugin starts closed; a search result that points at one opens it.
	const [ open, setOpen ] = useState( {} );
	useEffect( () => {
		if ( typeof jumpTo === 'string' && jumpTo.indexOf( 'product-' ) === 0 ) {
			setOpen( ( o ) => ( { ...o, [ jumpTo.slice( 8 ) ]: true } ) );
		}
	}, [ jumpTo ] );

	const overrides = form.settings.contexts || {};
	const own = meta.contexts.filter( ( c ) => c.source === OWN );

	const grouped = meta.contexts
		.filter( ( c ) => c.source !== OWN )
		.reduce( ( map, c ) => map.set( c.product, [ ...( map.get( c.product ) || [] ), c ] ), new Map() );
	// Plugins that registered themselves through GemOffload's public API.
	const isThirdParty = ( contexts ) => contexts.every( ( c ) => c.third_party );
	const products = new Map( [ ...grouped ].filter( ( [ , contexts ] ) => ! isThirdParty( contexts ) ) );
	const thirdParty = new Map( [ ...grouped ].filter( ( [ , contexts ] ) => isThirdParty( contexts ) ) );

	const stored = ( context ) => {
		const o = overrides[ context.key ] || {};
		return {
			enabled: o.enabled ?? context.enabled,
			visibility: o.visibility ?? context.visibility,
			kinds: asMap( o.kinds ),
		};
	};

	const setContext = ( context, patch ) => setSetting( [ 'contexts', context.key ], { ...stored( context ), ...patch } );

	// One write for the whole card, so switching several contexts keeps them all.
	const setProduct = ( contexts, value ) => {
		const next = { ...overrides };
		contexts.forEach( ( c ) => {
			next[ c.key ] = { ...stored( c ), enabled: value };
		} );
		setSetting( [ 'contexts' ], next );
	};

	const setRow = ( row, value, contexts ) => {
		if ( ! row.kind ) {
			setContext( row.context, { enabled: value } );
			return;
		}
		const current = stored( row.context );
		let kinds = current.kinds;
		// Switching one kind on in a card that is off turns on only that kind.
		if ( ! current.enabled && value ) {
			kinds = Object.fromEntries( rowsFor( contexts, overrides ).filter( ( r ) => r.context.key === row.context.key ).map( ( r ) => [ r.kind, false ] ) );
		}
		setContext( row.context, { enabled: current.enabled || value, kinds: { ...kinds, [ row.kind ]: value } } );
	};

	const builtIn = new Set( catalog.filter( ( row ) => ! row.third_party ).map( ( row ) => row.product ) );
	// Products with nothing to set up here yet: not installed, switched off, or too old.
	const notYet = catalog.filter( ( row ) => ! products.has( row.product ) && ! thirdParty.has( row.product ) );
	const pendingBuiltIn = notYet.filter( ( row ) => ! row.third_party );
	const pendingThirdParty = notYet.filter( ( row ) => row.third_party );
	const pending = pendingBuiltIn
		.sort( ( a, b ) => [ 'active', 'inactive', 'missing' ].indexOf( a.state ) - [ 'active', 'inactive', 'missing' ].indexOf( b.state ) );

	const renderProducts = ( map ) =>
		[ ...map ].map( ( [ product, contexts ] ) => {
						const rows = rowsFor( contexts, overrides );
						const onCount = rows.filter( ( r ) => r.on ).length;
						const anyOn = contexts.some( ( c ) => stored( c ).enabled );
						const single = rows.length === 1 && ! rows[ 0 ].kind;
						const name = slug( product );
						const toggle = <GOSToggle checked={ anyOn } onChange={ ( v ) => setProduct( contexts, v ) } label={ product } />;
						const shared = { id: `product-${ name }`, icon: product, title: product, builtIn: builtIn.has( product ), thirdParty: thirdParty.has( product ) };

						// One setting and nothing to open.
						if ( single ) {
							return (
								<ProductRow
									key={ product }
									{ ...shared }
									summary={ rows[ 0 ].description || rows[ 0 ].label }
									aside={
										<>
											<Bucket visibility={ rows[ 0 ].context.visibility } />
											{ toggle }
										</>
									}
								/>
							);
						}

						return (
							<ProductRow
								key={ product }
								{ ...shared }
								summary={
									anyOn
										? /* translators: 1: file types switched on, 2: all file types */
										  sprintf( __( '%1$d of %2$d file types on', 'gemoffload' ), onCount, rows.length )
										: __( 'Off', 'gemoffload' )
								}
								open={ !! open[ name ] }
								onToggle={ () => setOpen( ( o ) => ( { ...o, [ name ]: ! o[ name ] } ) ) }
								aside={ toggle }
							>
								{ rows.map( ( row ) => (
									<SettingRow key={ row.id } label={ row.label } description={ row.description }>
										<Bucket visibility={ row.context.visibility } />
										<GOSToggle size="sm" checked={ !! row.on } onChange={ ( v ) => setRow( row, v, contexts ) } label={ row.label } />
									</SettingRow>
								) ) }
							</ProductRow>
						);
		} );

	const needsPrivate = meta.contexts.some( ( c ) => c.source !== OWN && c.visibility === 'private' );

	return (
		<>
			<BackupNotice onOpenBackups={ onOpenBackups } />

			{ meta.private_bucket?.exposed && (
				<GOSAlert type="error">{ __( 'The private bucket is publicly readable, so no private files are uploaded. Block public access, then test the connection.', 'gemoffload' ) }</GOSAlert>
			) }
			{ needsPrivate && ! meta.private_bucket?.usable && ! meta.private_bucket?.exposed && (
				<GOSAlert type="warning">{ __( 'Add a private bucket under Connection to protect private files. Until then they stay where they are.', 'gemoffload' ) }</GOSAlert>
			) }

			{ meta.old_address_failing?.length > 0 && (
				<GOSAlert type="warning">
					{ sprintf(
						/* translators: %s: file extensions */
						__( 'This server doesn\'t pass missing %s files to WordPress, so plugin files of these types also stay on the server, where their old address still opens them.', 'gemoffload' ),
						meta.old_address_failing.join( ', ' )
					) }
				</GOSAlert>
			) }

			{ products.size === 0 && thirdParty.size === 0 && pending.length === 0 && pendingThirdParty.length === 0 && (
				<p className="rounded-[8px] border border-[var(--gemoffload-border-color)] p-4 text-[13px] text-[var(--gemoffload-font-secondary-color)]">
					{ __( 'No supported plugin is active. Activate Academy LMS, StoreEngine, TruePlayer, QuizPress, GemBoards, aBlocks Pro, Zaplane, ZenCommunity or another plugin that works with GemOffload, and it appears here.', 'gemoffload' ) }
				</p>
			) }

			{ products.size > 0 && (
				<ProductSection title={ __( 'Active plugins', 'gemoffload' ) } count={ products.size }>
					{ renderProducts( products ) }
				</ProductSection>
			) }
			{ pending.length > 0 && (
				<ProductSection title={ __( 'Not in use yet', 'gemoffload' ) } count={ pending.length }>
					{ pending.map( ( row ) => (
						<PendingProduct key={ row.product } row={ row } busy={ busy } isDirty={ isDirty } onRun={ run } />
					) ) }
				</ProductSection>
			) }

			{ ( thirdParty.size > 0 || pendingThirdParty.length > 0 ) && (
				<ProductSection title={ __( 'Third-party integrations', 'gemoffload' ) } count={ thirdParty.size + pendingThirdParty.length }>
					{ renderProducts( thirdParty ) }
					{ pendingThirdParty.map( ( row ) => (
						<PendingProduct key={ row.product } row={ row } busy={ busy } isDirty={ isDirty } onRun={ run } />
					) ) }
				</ProductSection>
			) }

			{ own.length > 0 && (
				<ProductSection id="media-contexts" title={ __( 'Media library', 'gemoffload' ) }>
					{ own.map( ( context ) => (
						<ProductRow
							key={ context.key }
							icon={ context.visibility === 'private' ? 'media-private' : 'media' }
							title={ context.label }
							summary={ context.description }
							aside={
								<>
									<Bucket visibility={ context.visibility } />
									<GOSToggle checked={ stored( context ).enabled } onChange={ ( v ) => setContext( context, { enabled: v } ) } label={ context.label } />
								</>
							}
						/>
					) ) }
				</ProductSection>
			) }

			<DeveloperGuide />
		</>
	);
};

export default ProductsTab;
