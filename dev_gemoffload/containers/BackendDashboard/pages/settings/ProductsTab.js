import React from 'react';
import { __, sprintf } from '@wordpress/i18n';
import GOSToggle from '@GOSComponents/GOSToggle';
import GOSAlert from '@GOSComponents/GOSAlert';
import StatusPill from '@GOSComponents/StatusPill';
import { SectionTitle } from './common';

// PHP sends an empty map as [].
const asMap = ( value ) => ( value && ! Array.isArray( value ) ? value : {} );

const OWN = 'GemOffload';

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

const Row = ( { label, description, checked, onChange, extra } ) => (
	<div className="flex items-center justify-between gap-4 px-4 py-3">
		<div className="min-w-0 max-w-[520px]">
			<div className="text-[13px] font-medium">{ label }</div>
			{ description && <p className="mt-0.5 text-[12px] text-[var(--gemoffload-font-secondary-color)]">{ description }</p> }
		</div>
		<div className="flex items-center gap-4">
			{ extra }
			<GOSToggle size="sm" checked={ !! checked } onChange={ onChange } label={ label } />
		</div>
	</div>
);

/**
 * One card for each active product that stores files through GemOffload, with
 * a main switch and that product's own kinds of file.
 */
const ProductsTab = ( { form, meta, setSetting } ) => {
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

	const needsPrivate = meta.contexts.some( ( c ) => c.source !== OWN && c.visibility === 'private' );

	return (
		<div className="flex flex-col gap-6">
			<SectionTitle
				title={ __( 'Plugins', 'gemoffload' ) }
				description={ __( 'GemOffload finds the active plugins it supports and lists what each one stores. Switching something off keeps new files where they are. Files already private stay private.', 'gemoffload' ) }
			/>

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

			{ products.size === 0 && (
				<p className="rounded-[8px] border border-[var(--gemoffload-border-color)] p-4 text-[13px] text-[var(--gemoffload-font-secondary-color)]">
					{ __( 'No supported plugin is active. Activate Academy LMS, StoreEngine, TruePlayer, QuizPress, GemBoards, aBlocks Pro, Zaplane, ZenCommunity or another plugin that works with GemOffload, and it appears here.', 'gemoffload' ) }
				</p>
			) }

			{ [ ...products ].map( ( [ product, contexts ] ) => {
				const rows = rowsFor( contexts, overrides );
				const onCount = rows.filter( ( r ) => r.on ).length;
				const anyOn = contexts.some( ( c ) => stored( c ).enabled );
				const single = rows.length === 1 && ! rows[ 0 ].kind;

				return (
					<div key={ product } className="overflow-hidden rounded-[8px] border border-[var(--gemoffload-border-color)]">
						<div className="flex flex-wrap items-center justify-between gap-4 p-4">
							<div className="min-w-0 max-w-[520px]">
								<div className="text-[14px] font-semibold">{ product }</div>
								<p className="mt-1 text-[13px] text-[var(--gemoffload-font-secondary-color)]">
									{ ! anyOn
										? __( 'Off', 'gemoffload' )
										: single
											? rows[ 0 ].description || rows[ 0 ].label
											: /* translators: 1: file types switched on, 2: all file types */
											sprintf( __( '%1$d of %2$d file types on', 'gemoffload' ), onCount, rows.length ) }
								</p>
							</div>
							<div className="flex items-center gap-4">
								{ single && <Bucket visibility={ rows[ 0 ].context.visibility } /> }
								<GOSToggle checked={ anyOn } onChange={ ( v ) => setProduct( contexts, v ) } label={ product } />
							</div>
						</div>
						{ ! single && (
							<details className="border-t border-[var(--gemoffload-border-color)]">
								<summary className="cursor-pointer px-4 py-2.5 text-[13px] font-medium">{ __( 'File types', 'gemoffload' ) }</summary>
								<div className="flex flex-col divide-y divide-[var(--gemoffload-border-color)] bg-[var(--gemoffload-secondary-color)]">
									{ rows.map( ( row ) => (
										<Row key={ row.id } label={ row.label } description={ row.description } checked={ row.on } onChange={ ( v ) => setRow( row, v, contexts ) } extra={ <Bucket visibility={ row.context.visibility } /> } />
									) ) }
								</div>
							</details>
						) }
					</div>
				);
			} ) }

			{ own.length > 0 && (
				<div>
					<SectionTitle title={ __( 'Media library', 'gemoffload' ) } />
					<div className="flex flex-col divide-y divide-[var(--gemoffload-border-color)] rounded-[8px] border border-[var(--gemoffload-border-color)]">
						{ own.map( ( context ) => (
							<Row key={ context.key } label={ context.label } description={ context.description } checked={ stored( context ).enabled } onChange={ ( v ) => setContext( context, { enabled: v } ) } extra={ <Bucket visibility={ context.visibility } /> } />
						) ) }
					</div>
				</div>
			) }
		</div>
	);
};

export default ProductsTab;
