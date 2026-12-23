import { useCallback, useEffect, useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';

const NS = '/gemoffload/v1/';

// PHP sends an empty map as [].
const asMap = ( value ) => ( value && ! Array.isArray( value ) ? value : {} );

const Switch = ( { checked, onChange, label } ) => (
	<button type="button" role="switch" aria-checked={ checked } aria-label={ label } className={ `gemoffload-academy__switch${ checked ? ' is-on' : '' }` } onClick={ () => onChange( ! checked ) }>
		<span />
	</button>
);

/** Every file type of the product, with whether it is on now, as the form has it. */
const rowsOf = ( contexts, draft ) =>
	contexts.flatMap( ( context ) => {
		const d = draft[ context.key ] || {};
		const enabled = d.enabled ?? context.enabled;
		const kinds = Object.entries( asMap( context.kinds ) );
		if ( kinds.length ) {
			return kinds.map( ( [ kind, info ] ) => ( {
				id: `${ context.key }:${ kind }`,
				context,
				kind,
				label: info.label,
				description: info.description,
				on: enabled && ( asMap( d.kinds )[ kind ] ?? info.enabled ?? true ),
			} ) );
		}
		return [ { id: context.key, context, label: context.label, description: context.description, on: enabled } ];
	} );

const filesPath = ( product, action = '' ) => `${ NS }integrations/${ action || 'files' }?product=${ encodeURIComponent( product ) }`;

export default function CloudStorage( { product, name } ) {
	const [ data, setData ] = useState( null );
	const [ files, setFiles ] = useState( null );
	const [ filesState, setFilesState ] = useState( { busy: '', error: '', ack: false } );
	const [ draft, setDraft ] = useState( {} );
	const [ state, setState ] = useState( { loading: true, saving: false, error: '', saved: false, backup: null } );

	const apply = ( payload ) => {
		setData( payload );
		setDraft( {} );
	};

	useEffect( () => {
		window.wp
			.apiFetch( { path: `${ NS }settings` } )
			.then( ( payload ) => {
				apply( payload );
				setState( ( s ) => ( { ...s, loading: false } ) );
			} )
			.catch( ( e ) => setState( ( s ) => ( { ...s, loading: false, error: e.message || __( 'Cloud storage settings could not be loaded.', 'gemoffload' ) } ) ) );
	}, [] );

	const loadFiles = useCallback( () => {
		window.wp
			.apiFetch( { path: filesPath( product ) } )
			.then( setFiles )
			.catch( ( e ) => setFilesState( ( s ) => ( { ...s, error: e.message || __( 'The file counts could not be loaded.', 'gemoffload' ) } ) ) );
	}, [ product ] );

	useEffect( loadFiles, [ loadFiles ] );

	// While files are being moved, keep the counts fresh.
	const moving = !! files?.integrations?.some( ( i ) => 'running' === i.move.status );
	useEffect( () => {
		if ( ! moving ) {
			return undefined;
		}
		const timer = window.setInterval( loadFiles, 5000 );
		return () => window.clearInterval( timer );
	}, [ moving, loadFiles ] );

	// Run a files action (move or retry) and show what it returns.
	const filesAction = ( action, body = {} ) => {
		setFilesState( ( s ) => ( { ...s, busy: action, error: '' } ) );
		window.wp
			.apiFetch( { path: filesPath( product, action ), method: 'POST', data: { ...body, ...( filesState.ack ? { acknowledge_backup: true } : {} ) } } )
			.then( ( payload ) => {
				setFiles( payload );
				setFilesState( ( s ) => ( { ...s, busy: '' } ) );
			} )
			.catch( ( e ) => setFilesState( ( s ) => ( { ...s, busy: '', error: e.message || __( 'That could not be done.', 'gemoffload' ) } ) ) );
	};

	const contexts = ( data?.contexts || [] ).filter( ( c ) => c.product === product );
	const dirty = Object.keys( draft ).length > 0;

	const stored = useCallback(
		( context ) => {
			const d = draft[ context.key ] || {};
			return { enabled: d.enabled ?? context.enabled, kinds: { ...asMap( d.kinds ) } };
		},
		[ draft ]
	);

	const setProduct = ( value ) => {
		const next = { ...draft };
		contexts.forEach( ( c ) => {
			next[ c.key ] = { ...stored( c ), enabled: value };
		} );
		setDraft( next );
		setState( ( s ) => ( { ...s, saved: false } ) );
	};

	const setRow = ( row, value ) => {
		const current = stored( row.context );
		const wasOn = current.enabled;
		let kinds = current.kinds;
		// Switching one type on in a product that is off turns on only that type.
		if ( row.kind && ! wasOn && value ) {
			kinds = Object.fromEntries( rowsOf( contexts, draft ).filter( ( r ) => r.context.key === row.context.key && r.kind ).map( ( r ) => [ r.kind, false ] ) );
		}
		setDraft( {
			...draft,
			[ row.context.key ]: row.kind ? { enabled: wasOn || value, kinds: { ...kinds, [ row.kind ]: value } } : { enabled: value, kinds },
		} );
		setState( ( s ) => ( { ...s, saved: false } ) );
	};

	const save = ( acknowledge = false ) => {
		setState( ( s ) => ( { ...s, saving: true, error: '', backup: null } ) );
		window.wp
			.apiFetch( { path: `${ NS }settings`, method: 'POST', data: { settings: { contexts: draft }, ...( acknowledge ? { acknowledge_backup: true } : {} ) } } )
			.then( ( payload ) => {
				apply( payload );
				loadFiles();
				setState( ( s ) => ( { ...s, saving: false, saved: true } ) );
			} )
			.catch( ( e ) => {
				// Not a failure: switching file types on needs a backup first.
				if ( e.code === 'gemoffload_backup_needed' ) {
					setState( ( s ) => ( { ...s, saving: false, backup: e.message } ) );
					return;
				}
				setState( ( s ) => ( { ...s, saving: false, error: e.message || __( 'The settings could not be saved.', 'gemoffload' ) } ) );
			} );
	};

	if ( state.loading ) {
		return <div className="gemoffload-academy"><p className="gemoffload-academy__muted">{ __( 'Loading…', 'gemoffload' ) }</p></div>;
	}
	if ( state.error && ! data ) {
		return <div className="gemoffload-academy"><p className="gemoffload-academy__error">{ state.error }</p></div>;
	}

	const adminUrl = window.GemOffloadProductSettings?.adminUrl || '';
	const rows = rowsOf( contexts, draft );
	const anyOn = contexts.some( ( c ) => stored( c ).enabled );
	const connected = !! data?.settings?.enabled;
	const privateReady = !! data?.private_bucket?.usable && ! data?.private_bucket?.exposed;
	const onCount = rows.filter( ( r ) => r.on ).length;
	const integrations = files?.integrations || [];
	const needsAck = !! files && ! files.backup?.ok;

	return (
		<div className="gemoffload-academy">
			<div className="gemoffload-academy__head">
				<div>
					<h3 className="gemoffload-academy__title">{ __( 'Cloud storage', 'gemoffload' ) }</h3>
					<p className="gemoffload-academy__muted">{ sprintf( /* translators: %s: product name. */ __( 'Choose which %s files are stored in your cloud bucket. Powered by GemOffload.', 'gemoffload' ), name ) }</p>
				</div>
				<button type="button" className="gemoffload-academy__save" disabled={ ! dirty || state.saving } onClick={ () => save() }>
					{ state.saving ? __( 'Saving…', 'gemoffload' ) : __( 'Save changes', 'gemoffload' ) }
				</button>
			</div>

			<div className="gemoffload-academy__status">
				<span className={ `gemoffload-academy__pill ${ connected ? 'is-ok' : 'is-warn' }` }>{ connected ? __( 'Offloading is on', 'gemoffload' ) : __( 'Not connected', 'gemoffload' ) }</span>
				<span className={ `gemoffload-academy__pill ${ privateReady ? 'is-ok' : 'is-warn' }` }>{ privateReady ? __( 'Private bucket ready', 'gemoffload' ) : __( 'No private bucket', 'gemoffload' ) }</span>
				<a className="gemoffload-academy__link" href={ `${ adminUrl }admin.php?page=gemoffload-settings&tab=connection` }>{ __( 'Connection settings', 'gemoffload' ) }</a>
				<a className="gemoffload-academy__link" href={ `${ adminUrl }admin.php?page=gemoffload-settings&tab=backups` }>{ __( 'Backups', 'gemoffload' ) }</a>
			</div>

			{ ! connected && (
				<p className="gemoffload-academy__notice">{ __( 'Connect a storage account in GemOffload first. Until then these switches change nothing.', 'gemoffload' ) }</p>
			) }
			{ connected && ! privateReady && (
				<p className="gemoffload-academy__notice">{ __( 'Add a private bucket in GemOffload to protect paid and student files. Until then they stay on this server.', 'gemoffload' ) }</p>
			) }

			{ state.backup && (
				<div className="gemoffload-academy__notice is-ask" role="alert">
					<p>{ state.backup }</p>
					<div className="gemoffload-academy__actions">
						<a className="gemoffload-academy__save" href={ `${ adminUrl }admin.php?page=gemoffload-settings&tab=backups` }>{ __( 'Open Backups', 'gemoffload' ) }</a>
						<button type="button" className="gemoffload-academy__later" onClick={ () => save( true ) }>{ __( 'I have a backup, continue', 'gemoffload' ) }</button>
					</div>
				</div>
			) }
			{ state.error && <p className="gemoffload-academy__error">{ state.error }</p> }
			{ state.saved && ! dirty && <p className="gemoffload-academy__ok">{ __( 'Saved.', 'gemoffload' ) }</p> }

			<div className="gemoffload-academy__card">
				<div className="gemoffload-academy__row is-main">
					<div>
						<strong>{ sprintf( /* translators: %s: product name. */ __( 'Store %s files in the cloud', 'gemoffload' ), name ) }</strong>
						<span>{ anyOn ? sprintf( /* translators: 1: file types on, 2: all file types */ __( '%1$d of %2$d file types on', 'gemoffload' ), onCount, rows.length ) : __( 'Off', 'gemoffload' ) }</span>
					</div>
					<Switch checked={ anyOn } onChange={ setProduct } label={ sprintf( /* translators: %s: product name. */ __( 'Store %s files in the cloud', 'gemoffload' ), name ) } />
				</div>
				{ rows.map( ( row ) => (
					<div className="gemoffload-academy__row" key={ row.id }>
						<div>
							<strong>{ row.label }</strong>
							<span>{ row.description }</span>
						</div>
						<div className="gemoffload-academy__aside">
							<span className={ `gemoffload-academy__tag ${ row.context.visibility === 'private' ? 'is-private' : 'is-public' }` }>
								{ row.context.visibility === 'private' ? __( 'Private bucket', 'gemoffload' ) : __( 'Public bucket', 'gemoffload' ) }
							</span>
							<Switch checked={ !! row.on } onChange={ ( v ) => setRow( row, v ) } label={ row.label } />
						</div>
					</div>
				) ) }
			</div>

			<div className="gemoffload-academy__files">
				<h3 className="gemoffload-academy__title">{ __( 'Your files', 'gemoffload' ) }</h3>
				{ filesState.error && <p className="gemoffload-academy__error" role="alert">{ filesState.error }</p> }
				{ ! files && ! filesState.error && <p className="gemoffload-academy__muted">{ __( 'Loading…', 'gemoffload' ) }</p> }
				{ integrations.length > 0 && (
					<div className="gemoffload-academy__card">
						{ needsAck && (
							<div className="gemoffload-academy__row is-main">
								<div>
									<strong>{ __( 'I have a recent backup of my own that I can restore.', 'gemoffload' ) }</strong>
									<span>{ __( 'Moving files needs a recent backup. Turn this on to enable Move existing files.', 'gemoffload' ) }</span>
								</div>
								<Switch checked={ filesState.ack } label={ __( 'I have a recent backup of my own that I can restore.', 'gemoffload' ) } onChange={ ( ack ) => setFilesState( ( st ) => ( { ...st, ack } ) ) } />
							</div>
						) }
						{ integrations.map( ( item ) => {
							const { counts, move } = item;
							return (
								<div className="gemoffload-academy__row" key={ item.key }>
									<div>
										<strong>
											{ integrations.length > 1 ? `${ item.label }: ` : '' }
											{ sprintf(
												/* translators: 1: files stored, 2: total size, 3: waiting, 4: failed, 5: removed from server */
												__( '%1$d stored (%2$s), %3$d waiting, %4$d failed, %5$d removed from this server', 'gemoffload' ),
												counts.stored,
												counts.size,
												counts.waiting,
												counts.failed,
												counts.removed
											) }
										</strong>
										{ 'running' === move.status && (
											<>
												<span>{ sprintf( /* translators: 1: files checked, 2: files in total */ __( 'Working: %1$d of %2$d files checked.', 'gemoffload' ), move.done, move.total ) }</span>
												<progress className="gemoffload-academy__progress" max={ Math.max( 1, move.total ) } value={ move.done } />
											</>
										) }
										{ 'done' === move.status && (
											<span>{ sprintf( /* translators: %d: files checked */ __( 'Last run checked %d files. Uploads continue in the background.', 'gemoffload' ), move.done ) }</span>
										) }
										{ 'running' !== move.status && 'done' !== move.status && (
											<span>{ __( 'Copies the files already on this server to the cloud, according to the switches above.', 'gemoffload' ) }</span>
										) }
									</div>
									<div className="gemoffload-academy__aside">
										{ item.counts.failed > 0 && (
											<button type="button" className="gemoffload-academy__secondary" disabled={ !! filesState.busy } onClick={ () => filesAction( 'retry' ) }>
												{ __( 'Retry failed uploads', 'gemoffload' ) }
											</button>
										) }
										<button
											type="button"
											className="gemoffload-academy__save"
											disabled={ ! connected || 'running' === move.status || !! filesState.busy || ( needsAck && ! filesState.ack ) }
											onClick={ () => filesAction( 'move', { key: item.key } ) }
										>
											{ 'move' === filesState.busy ? __( 'Starting…', 'gemoffload' ) : __( 'Move existing files', 'gemoffload' ) }
										</button>
									</div>
								</div>
							);
						} ) }
					</div>
				) }
			</div>
		</div>
	);
}
