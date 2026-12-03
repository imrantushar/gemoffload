import React, { useEffect, useState } from 'react';
import { useDispatch } from 'react-redux';
import { ChevronRight } from 'lucide-react';
import { __, sprintf } from '@wordpress/i18n';
import GOSToggle from '@GOSComponents/GOSToggle';
import GOSAlert from '@GOSComponents/GOSAlert';
import BackupNotice from '@GOSComponents/BackupNotice';
import StatusPill from '@GOSComponents/StatusPill';
import { getSettings } from '@GOSRedux/Slices/settingSlice/settingSlice';
import PendingProduct, { BuiltIn, useProducts } from './PendingProduct';
import { SettingRow, SettingsGroup, slug } from './common';

// PHP sends an empty map as [].
const asMap = ( value ) => ( value && ! Array.isArray( value ) ? value : {} );

const OWN = 'GemOffload';

/**
 * A plugin's file types in a card whose header opens and closes it. The
 * plugin's main switch stays in the header, so it can be used while closed.
 * A plugin with one setting and nothing to open (`flat`) gets the same card
 * without the arrow.
 */
const ProductGroup = ( { id, title, builtIn, summary, open, onToggle, master, flat = false, children } ) => {
	const text = (
		<span className="min-w-0">
			<span className="flex flex-wrap items-center gap-2 text-[15px] font-semibold">
				{ title }
				{ builtIn && <BuiltIn /> }
			</span>
			<span className="block text-[13px] font-normal text-[var(--gemoffload-font-secondary-color)]">{ summary }</span>
		</span>
	);
	return (
		<div className="gemoffload-group" id={ `gos-setting-${ id }` }>
			<div className="gemoffload-setting-card is-flush">
				<div className={ `flex items-center justify-between gap-4 px-6 py-4${ open ? ' border-b border-[var(--gemoffload-border-color)]' : '' }` }>
					{ flat ? (
						// One setting and nothing to open: the same card, without the arrow.
						<div className="flex min-w-0 flex-1 items-center gap-3">
							<span className="w-[18px] shrink-0" aria-hidden="true" />
							{ text }
						</div>
					) : (
						<button type="button" className="gemoffload-collapse__toggle" onClick={ onToggle } aria-expanded={ open }>
							<ChevronRight size={ 18 } className="shrink-0 text-[var(--gemoffload-text-muted)]" style={ { transform: open ? 'rotate(90deg)' : 'none', transition: 'transform .12s' } } />
							{ text }
						</button>
					) }
					{ master }
				</div>
				{ open && children }
			</div>
		</div>
	);
};

/**
 * The switches inside one card: a context's kinds, or, for a product with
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
 * One card for each active product that stores files through GemOffload, with
 * a main switch and that product's own kinds of file.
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

	const products = meta.contexts
		.filter( ( c ) => c.source !== OWN )
		.reduce( ( map, c ) => map.set( c.product, [ ...( map.get( c.product ) || [] ), c ] ), new Map() );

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

	const builtIn = new Set( catalog.map( ( row ) => row.product ) );
	// Products with nothing to set up here yet: not installed, switched off, or too old.
	const pending = catalog
		.filter( ( row ) => ! products.has( row.product ) )
		.sort( ( a, b ) => [ 'active', 'inactive', 'missing' ].indexOf( a.state ) - [ 'active', 'inactive', 'missing' ].indexOf( b.state ) );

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

			{ products.size === 0 && pending.length === 0 && (
				<p className="rounded-[8px] border border-[var(--gemoffload-border-color)] p-4 text-[13px] text-[var(--gemoffload-font-secondary-color)]">
					{ __( 'No supported plugin is active. Activate Academy LMS, StoreEngine, TruePlayer, QuizPress, GemBoards, aBlocks Pro, Zaplane, ZenCommunity or another plugin that works with GemOffload, and it appears here.', 'gemoffload' ) }
				</p>
			) }

			{ [ ...products ].map( ( [ product, contexts ] ) => {
				const rows = rowsFor( contexts, overrides );
				const onCount = rows.filter( ( r ) => r.on ).length;
				const anyOn = contexts.some( ( c ) => stored( c ).enabled );
				const single = rows.length === 1 && ! rows[ 0 ].kind;

				if ( single ) {
					return (
						<ProductGroup
							key={ product }
							flat
							builtIn={ builtIn.has( product ) }
							id={ `product-${ slug( product ) }` }
							title={ product }
							summary={ rows[ 0 ].description || rows[ 0 ].label }
							master={
								<div className="flex shrink-0 items-center gap-3">
									<Bucket visibility={ rows[ 0 ].context.visibility } />
									<GOSToggle checked={ anyOn } onChange={ ( v ) => setProduct( contexts, v ) } label={ product } />
								</div>
							}
						/>
					);
				}

				const name = slug( product );
				return (
					<ProductGroup
						key={ product }
						id={ `product-${ name }` }
						title={ product }
						builtIn={ builtIn.has( product ) }
						summary={
							anyOn
								? /* translators: 1: file types switched on, 2: all file types */
								  sprintf( __( '%1$d of %2$d file types on', 'gemoffload' ), onCount, rows.length )
								: __( 'Off', 'gemoffload' )
						}
						open={ !! open[ name ] }
						onToggle={ () => setOpen( ( o ) => ( { ...o, [ name ]: ! o[ name ] } ) ) }
						master={ <GOSToggle checked={ anyOn } onChange={ ( v ) => setProduct( contexts, v ) } label={ product } /> }
					>
						{ rows.map( ( row ) => (
							<SettingRow key={ row.id } label={ row.label } description={ row.description }>
								<Bucket visibility={ row.context.visibility } />
								<GOSToggle size="sm" checked={ !! row.on } onChange={ ( v ) => setRow( row, v, contexts ) } label={ row.label } />
							</SettingRow>
						) ) }
					</ProductGroup>
				);
			} ) }

			{ pending.map( ( row ) => (
				<PendingProduct key={ row.product } row={ row } busy={ busy } isDirty={ isDirty } onRun={ run } />
			) ) }

			{ own.length > 0 && (
				<SettingsGroup id="media-contexts" title={ __( 'Media library', 'gemoffload' ) }>
					{ own.map( ( context ) => (
						<SettingRow key={ context.key } label={ context.label } description={ context.description }>
							<Bucket visibility={ context.visibility } />
							<GOSToggle checked={ stored( context ).enabled } onChange={ ( v ) => setContext( context, { enabled: v } ) } label={ context.label } />
						</SettingRow>
					) ) }
				</SettingsGroup>
			) }
		</>
	);
};

export default ProductsTab;
