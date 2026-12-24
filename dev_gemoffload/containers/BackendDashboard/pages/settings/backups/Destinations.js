import React, { useEffect, useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { Link2, Loader2, PlugZap, Plus, Trash2 } from 'lucide-react';
import Field from '@GOSComponents/Field';
import GOSAlert from '@GOSComponents/GOSAlert';
import GOSSelect from '@GOSComponents/GOSSelect';
import GOSToggle from '@GOSComponents/GOSToggle';
import StatusPill from '@GOSComponents/StatusPill';
import CodeBlock from '@GOSComponents/CodeBlock';
import { notify } from '@GOSUtils/helper';
import { SectionTitle } from '../common';
import { Card, request } from './shared';
import DestinationGuide, { fieldId } from './Guides';

// PHP sends an empty map as [].
const clone = ( rows ) => rows.map( ( r ) => ( { ...r, settings: Array.isArray( r.settings ) ? {} : { ...r.settings } } ) );

const Destinations = ( { data, setData, dispatch } ) => {
	const [ rows, setRows ] = useState( () => clone( data.config.destinations ) );
	const [ adding, setAdding ] = useState( '' );
	const [ busy, setBusy ] = useState( '' );
	const stored = JSON.stringify( data.config.destinations );
	const dirty = JSON.stringify( rows ) !== JSON.stringify( clone( data.config.destinations ) );
	const types = Object.fromEntries( data.types.map( ( t ) => [ t.type, t ] ) );

	useEffect( () => {
		setRows( clone( data.config.destinations ) );
	}, [ stored ] );

	const change = ( i, patch ) => setRows( rows.map( ( r, n ) => ( n === i ? { ...r, ...patch } : r ) ) );

	const add = ( type ) => {
		if ( ! type ) {
			return;
		}
		const settings = Object.fromEntries( types[ type ].fields.filter( ( f ) => undefined !== f.default ).map( ( f ) => [ f.key, f.default ] ) );
		setRows( [ ...rows, { id: '', type, label: types[ type ].label, enabled: true, settings, connected: false } ] );
		setAdding( '' );
	};

	const save = async () => {
		setBusy( 'save' );
		const res = await request( dispatch, 'post', 'backups/config', { destinations: rows } );
		setBusy( '' );
		if ( res ) {
			setData( res );
			notify( dispatch, __( 'Destinations saved.', 'gemoffload' ) );
		}
	};

	const act = async ( key, path, id, done ) => {
		setBusy( key + id );
		const res = await request( dispatch, 'post', path, { destination: id } );
		setBusy( '' );
		if ( res ) {
			done( res );
		}
	};

	return (
		<div className="flex flex-col gap-4">
			<SectionTitle title={ __( 'Where backups go', 'gemoffload' ) } description={ __( 'Every backup is sent to each destination that is switched on. Keep at least one away from this server.', 'gemoffload' ) } />

			{ rows.map( ( row, i ) => {
				const type = types[ row.type ];
				const saved = row.id && ! dirty;
				return (
					<Card key={ row.id || `new-${ i }` } className="flex flex-col gap-4">
						<div className="flex flex-wrap items-center justify-between gap-3">
							<div className="flex items-center gap-3">
								<GOSToggle checked={ row.enabled } onChange={ ( enabled ) => change( i, { enabled } ) } label={ __( 'Use this destination', 'gemoffload' ) } />
								<input className="gemoffload-input !w-[240px] font-semibold" aria-label={ __( 'Name', 'gemoffload' ) } value={ row.label } onChange={ ( e ) => change( i, { label: e.target.value } ) } />
								<span className="text-[12px] text-[var(--gemoffload-text-muted)]">{ type.label }</span>
								{ type.oauth && <StatusPill status={ row.connected ? 'ok' : 'warning' } label={ row.connected ? __( 'Connected', 'gemoffload' ) : __( 'Not connected', 'gemoffload' ) } /> }
							</div>
							<button type="button" className="gemoffload-btn gemoffload-btn--sm gemoffload-btn--outline" onClick={ () => setRows( rows.filter( ( r, n ) => n !== i ) ) } aria-label={ __( 'Remove', 'gemoffload' ) }>
								<Trash2 size={ 14 } />
							</button>
						</div>

						{ type.unavailable && <GOSAlert type="warning">{ type.unavailable }</GOSAlert> }

						<DestinationGuide row={ row } index={ i } type={ type } redirectUri={ data.redirect_uri } />

						<div className="grid grid-cols-1 gap-4 md:grid-cols-2">
							{ type.fields.map( ( field ) => {
								const value = row.settings[ field.key ] ?? '';
								const set = ( v ) => change( i, { settings: { ...row.settings, [ field.key ]: v } } );
								if ( 'toggle' === field.type ) {
									return (
										<div key={ field.key } className="flex items-center gap-3 text-[13px] md:col-span-2">
											<GOSToggle checked={ !! value } onChange={ set } label={ field.label } size="sm" />
											{ field.label }
										</div>
									);
								}
								return (
									<Field key={ field.key } label={ field.label } help={ field.help }>
										{ 'select' === field.type ? (
											<GOSSelect value={ value } onChange={ set } options={ Object.entries( field.options ).map( ( [ v, label ] ) => ( { value: v, label } ) ) } />
										) : (
											<input id={ fieldId( i, field.key ) } className="gemoffload-input" type={ 'password' === field.type ? 'password' : 'text' } autoComplete={ 'password' === field.type ? 'new-password' : 'off' } value={ value } onFocus={ ( e ) => 'password' === field.type && e.target.select() } onChange={ ( e ) => set( e.target.value ) } />
										) }
									</Field>
								);
							} ) }
						</div>

						{ type.oauth && <CodeBlock title={ __( 'Redirect address to add to your app', 'gemoffload' ) } code={ data.redirect_uri } /> }

						<div className="flex flex-wrap items-center gap-2">
							{ type.oauth && (
								<button type="button" className="gemoffload-btn gemoffload-btn--sm gemoffload-btn--soft" disabled={ ! saved || !! busy } onClick={ () => act( 'connect', 'backups/oauth/start', row.id, ( r ) => ( window.location.href = r.url ) ) }>
									<Link2 size={ 14 } />
									{ row.connected ? __( 'Reconnect', 'gemoffload' ) : __( 'Connect', 'gemoffload' ) }
								</button>
							) }
							{ type.oauth && row.connected && (
								<button type="button" className="gemoffload-btn gemoffload-btn--sm gemoffload-btn--outline" disabled={ ! saved || !! busy } onClick={ () => act( 'off', 'backups/oauth/disconnect', row.id, setData ) }>
									{ __( 'Disconnect', 'gemoffload' ) }
								</button>
							) }
							<button type="button" className="gemoffload-btn gemoffload-btn--sm gemoffload-btn--outline" disabled={ ! saved || !! busy } onClick={ () => act( 'test', 'backups/test', row.id, () => notify( dispatch, sprintf( /* translators: %s: destination */ __( '%s works: a test file was written, read and deleted.', 'gemoffload' ), row.label ) ) ) }>
								{ busy === 'test' + row.id ? <Loader2 size={ 14 } className="gemoffload-spin" /> : <PlugZap size={ 14 } /> }
								{ __( 'Test', 'gemoffload' ) }
							</button>
							{ ! saved && <span className="gemoffload-help">{ __( 'Save first to test or connect.', 'gemoffload' ) }</span> }
						</div>
					</Card>
				);
			} ) }

			<div className="flex flex-wrap items-center justify-between gap-3">
				<div className="flex items-center gap-2">
					<Plus size={ 16 } />
					<GOSSelect width={ 280 } value={ adding } placeholder={ __( 'Add a destination', 'gemoffload' ) } onChange={ add } options={ data.types.map( ( t ) => ( { value: t.type, label: t.label } ) ) } />
				</div>
				<button type="button" className="gemoffload-btn gemoffload-btn--primary" disabled={ ! dirty || !! busy } onClick={ save }>
					{ 'save' === busy ? __( 'Saving…', 'gemoffload' ) : __( 'Save destinations', 'gemoffload' ) }
				</button>
			</div>
		</div>
	);
};

export default Destinations;
