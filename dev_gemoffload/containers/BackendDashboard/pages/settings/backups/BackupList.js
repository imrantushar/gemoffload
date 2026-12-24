import React, { useRef, useState } from 'react';
import { __, _n, sprintf } from '@wordpress/i18n';
import { DatabaseBackup, Download, FileText, Loader2, Lock, RotateCcw, ShieldCheck, Trash2, RefreshCw, Upload } from 'lucide-react';
import GOSAlert from '@GOSComponents/GOSAlert';
import StatusPill from '@GOSComponents/StatusPill';
import ConfirmModal from '@GOSComponents/ConfirmModal';
import { API, namespace, errorMessage, formatBytes, formatDateTime, formatNumber, notify } from '@GOSUtils/helper';
import { SectionTitle } from '../common';
import { Card, Check, PARTS, PHASES, SEALED, offeredParts, request, toggleIn } from './shared';
import { startRestore } from './RestorePanel';

const CHUNK = 1024 * 1024;

const BackupList = ( { data, setData, dispatch, goTo } ) => {
	const config = data.config;
	const destinations = config.destinations.filter( ( d ) => d.enabled );
	const names = Object.fromEntries( [ [ '_local', __( 'This server', 'gemoffload' ) ], ...config.destinations.map( ( d ) => [ d.id, d.label ] ) ] );
	const [ parts, setParts ] = useState( config.components );
	const [ targets, setTargets ] = useState( destinations.map( ( d ) => d.id ) );
	const [ incremental, setIncremental ] = useState( false );
	const [ busy, setBusy ] = useState( '' );
	const [ modal, setModal ] = useState( null );
	const [ passphrase, setPassphrase ] = useState( '' );
	const picker = useRef();
	const running = data.running;

	const call = async ( key, path, body, done ) => {
		setBusy( key );
		const res = await request( dispatch, 'post', path, body );
		setBusy( '' );
		if ( res ) {
			setData( res );
			done?.( res );
		}
	};

	const showFiles = async ( row ) => {
		const res = await request( dispatch, 'get', 'backups/files', { id: row.id } );
		if ( res ) {
			setModal( { type: 'files', row, files: res.files } );
		}
	};

	const showLog = async ( id, restore ) => {
		const res = await request( dispatch, 'get', 'backups/log', { id, restore: restore ? 1 : 0 } );
		if ( res ) {
			setModal( { type: 'log', log: res.log || __( 'The log is empty.', 'gemoffload' ) } );
		}
	};

	const importFiles = async ( files ) => {
		setBusy( 'import' );
		try {
			for ( const file of files ) {
				for ( let offset = 0; offset < file.size; offset += CHUNK ) {
					const form = new FormData();
					form.append( 'name', file.name );
					form.append( 'offset', offset );
					form.append( 'total', file.size );
					form.append( 'chunk', file.slice( offset, offset + CHUNK ), 'chunk' );
					await API.post( `${ namespace }backups/import`, form, { headers: { 'content-type': 'multipart/form-data' } } );
				}
			}
			await call( 'rescan', 'backups/rescan', { passphrase }, () => notify( dispatch, __( 'Imported.', 'gemoffload' ) ) );
		} catch ( e ) {
			notify( dispatch, errorMessage( e ), 'error' );
		}
		setBusy( '' );
		picker.current.value = '';
	};

	return (
		<div className="flex flex-col gap-6">
			{ running ? (
				<GOSAlert
					type="info"
					title={ PHASES[ running.phase ] || running.phase }
					action={
						<button type="button" className="gemoffload-btn gemoffload-btn--sm gemoffload-btn--outline" onClick={ () => call( 'cancel', 'backups/cancel' ) }>
							{ __( 'Cancel', 'gemoffload' ) }
						</button>
					}
				>
					<div className="flex items-center gap-2">
						<Loader2 size={ 14 } className="gemoffload-spin" />
						<span>
							{ 'database' === running.phase && running.table && sprintf( /* translators: 1: table, 2: rows */ __( '%1$s, %2$s rows so far', 'gemoffload' ), running.table, formatNumber( running.rows ) ) }
							{ [ 'scan', 'archive' ].includes( running.phase ) && sprintf( /* translators: %s: files */ __( '%s files found', 'gemoffload' ), formatNumber( running.files ) ) }
							{ 'upload' === running.phase && sprintf( /* translators: 1: destination, 2: done, 3: total */ __( 'To %1$s: %2$d of %3$d files', 'gemoffload' ), names[ running.uploading ] || '', running.uploaded, running.archives ) }
						</span>
					</div>
					{ running.error && <div className="mt-1">{ sprintf( /* translators: %s: error */ __( 'Retrying after: %s', 'gemoffload' ), running.error ) }</div> }
				</GOSAlert>
			) : (
				<Card className="flex flex-col gap-4">
					<SectionTitle title={ __( 'Back up now', 'gemoffload' ) } />
					<div className="grid grid-cols-1 gap-2 md:grid-cols-3">
						{ offeredParts( data, parts ).map( ( [ key, label ] ) => (
							<Check key={ key } checked={ parts.includes( key ) } disabled={ SEALED.includes( key ) && ! config.encryption.enabled } onChange={ ( on ) => setParts( toggleIn( parts, key, on ) ) }>
								{ label }
								{ SEALED.includes( key ) && ! config.encryption.enabled && <span className="block text-[12px] text-[var(--gemoffload-text-muted)]">{ __( 'Needs encryption', 'gemoffload' ) }</span> }
							</Check>
						) ) }
					</div>
					{ destinations.length ? (
						<div className="flex flex-wrap items-center gap-4">
							<span className="gemoffload-label">{ __( 'Send to', 'gemoffload' ) }</span>
							{ destinations.map( ( d ) => (
								<Check key={ d.id } checked={ targets.includes( d.id ) } onChange={ ( on ) => setTargets( toggleIn( targets, d.id, on ) ) }>
									{ d.label }
								</Check>
							) ) }
						</div>
					) : (
						<GOSAlert type="warning" action={ <button type="button" className="gemoffload-btn gemoffload-btn--sm gemoffload-btn--primary" onClick={ () => goTo( 'destinations' ) }>{ __( 'Add one', 'gemoffload' ) }</button> }>
							{ __( 'Add a destination to store backups.', 'gemoffload' ) }
						</GOSAlert>
					) }
					{ data.documents > 0 && ! config.components.includes( 'documents' ) && (
						<GOSAlert type="warning" action={ <button type="button" className="gemoffload-btn gemoffload-btn--sm" onClick={ () => goTo( 'options' ) }>{ __( 'Include them', 'gemoffload' ) }</button> }>
							{ sprintf(
								/* translators: %d: number of documents */
								_n( 'StoreEngine keeps %d customer document outside the website folder. Scheduled backups leave it out until you tick "Point-of-sale customer documents", which needs encryption.', 'StoreEngine keeps %d customer documents outside the website folder. Scheduled backups leave them out until you tick "Point-of-sale customer documents", which needs encryption.', data.documents, 'gemoffload' ),
								data.documents
							) }
						</GOSAlert>
					) }
					{ ! config.encryption.enabled && <GOSAlert type="warning">{ __( 'Encryption is off. A backup holds every customer, order and password hash. Switch it on under "Schedule and security".', 'gemoffload' ) }</GOSAlert> }
					<div className="flex flex-wrap items-center justify-between gap-3">
						<Check checked={ incremental } onChange={ setIncremental }>{ __( 'Only files changed since the last backup (incremental)', 'gemoffload' ) }</Check>
						<button
							type="button"
							className="gemoffload-btn gemoffload-btn--primary"
							disabled={ !! data.blocker || ! parts.length || ! targets.length || 'run' === busy }
							onClick={ () => call( 'run', 'backups/run', { components: parts, destinations: targets, incremental } ) }
						>
							{ 'run' === busy ? <Loader2 size={ 16 } className="gemoffload-spin" /> : <DatabaseBackup size={ 16 } /> }
							{ __( 'Back up now', 'gemoffload' ) }
						</button>
					</div>
				</Card>
			) }

			{ ! running && data.last && 'ok' !== data.last.status && (
				<GOSAlert
					type={ 'partial' === data.last.status ? 'warning' : 'error' }
					title={ __( 'The last backup had a problem', 'gemoffload' ) }
					action={ data.last.id && <button type="button" className="gemoffload-btn gemoffload-btn--sm gemoffload-btn--outline" onClick={ () => showLog( data.last.id ) }>{ __( 'Log', 'gemoffload' ) }</button> }
				>
					{ data.last.message }
				</GOSAlert>
			) }

			<div className="flex flex-col gap-3">
				<div className="flex flex-wrap items-end justify-between gap-3">
					<SectionTitle title={ __( 'Stored backups', 'gemoffload' ) } description={ __( 'On a new server: add the same destination, then rescan.', 'gemoffload' ) } />
					<div className="mb-4 flex flex-wrap items-center gap-2">
						<input type="password" className="gemoffload-input !w-[190px]" autoComplete="new-password" placeholder={ __( 'Passphrase (if not saved)', 'gemoffload' ) } value={ passphrase } onChange={ ( e ) => setPassphrase( e.target.value ) } />
						<button type="button" className="gemoffload-btn gemoffload-btn--outline" disabled={ !! busy } onClick={ () => call( 'rescan', 'backups/rescan', { passphrase }, ( r ) => notify( dispatch, r.problems?.length ? r.problems.join( ' ' ) : sprintf( /* translators: %d: count */ __( '%d backups found.', 'gemoffload' ), r.found ), r.problems?.length ? 'error' : 'success' ) ) }>
							<RefreshCw size={ 15 } className={ 'rescan' === busy ? 'gemoffload-spin' : '' } />
							{ __( 'Rescan', 'gemoffload' ) }
						</button>
						<input ref={ picker } type="file" multiple hidden onChange={ ( e ) => importFiles( [ ...e.target.files ] ) } />
						<button type="button" className="gemoffload-btn gemoffload-btn--outline" disabled={ !! busy } onClick={ () => picker.current.click() }>
							<Upload size={ 15 } />
							{ 'import' === busy ? __( 'Importing…', 'gemoffload' ) : __( 'Import files', 'gemoffload' ) }
						</button>
					</div>
				</div>

				<div className="overflow-x-auto rounded-[8px] border border-[var(--gemoffload-border-color)]">
					<table className="gemoffload-table">
						<thead>
							<tr>
								<th>{ __( 'Created', 'gemoffload' ) }</th>
								<th>{ __( 'Contains', 'gemoffload' ) }</th>
								<th>{ __( 'Stored at', 'gemoffload' ) }</th>
								<th className="text-right">{ __( 'Actions', 'gemoffload' ) }</th>
							</tr>
						</thead>
						<tbody>
							{ ! data.backups.length && (
								<tr>
									<td colSpan="4" className="text-[var(--gemoffload-text-muted)]">{ __( 'No backups yet.', 'gemoffload' ) }</td>
								</tr>
							) }
							{ data.backups.map( ( row ) => (
								<tr key={ row.id }>
									<td>
										<div className="flex items-center gap-1.5 whitespace-nowrap font-medium">
											{ formatDateTime( row.created_at ) }
											{ row.encrypted && <Lock size={ 13 } aria-label={ __( 'Encrypted', 'gemoffload' ) } /> }
										</div>
										<div className="text-[12px] text-[var(--gemoffload-text-muted)]">
											{ formatBytes( row.size ) } · { 'incremental' === row.type ? __( 'Incremental', 'gemoffload' ) : __( 'Full', 'gemoffload' ) } · { row.trigger }
										</div>
										{ row.lost > 0 && (
											<span className="mt-1 inline-block" title={ __( 'These were missing from cloud storage when the backup ran, so they are not in it. The log names them.', 'gemoffload' ) }>
												<StatusPill status="warning" label={ sprintf( /* translators: %d: number of files */ _n( '%d file left out', '%d files left out', row.lost, 'gemoffload' ), row.lost ) } />
											</span>
										) }
									</td>
									<td className="text-[12px]">{ row.components.map( ( c ) => PARTS[ c ] || c ).join( ', ' ) }</td>
									<td>
										<div className="flex flex-wrap gap-1">
											{ row.destinations.map( ( d ) => <StatusPill key={ d } status="ok" label={ names[ d ] || d } /> ) }
											{ Object.entries( row.failed ).map( ( [ d, why ] ) => <span key={ d } title={ why }><StatusPill status="failed" label={ names[ d ] || d } /></span> ) }
										</div>
									</td>
									<td>
										<div className="flex justify-end gap-1">
											{ [
												[ RotateCcw, __( 'Restore', 'gemoffload' ), () => setModal( { type: 'restore', row, parts: row.components.filter( ( c ) => 'config' !== c ), destination: row.destinations[ 0 ], safety: true, passphrase: '', allow: false, sure: false } ) ],
												[ ShieldCheck, __( 'Verify', 'gemoffload' ), () => startRestore( dispatch, setData, data, { id: row.id, verify: true, passphrase } ) ],
												[ Download, __( 'Download', 'gemoffload' ), () => showFiles( row ) ],
												[ FileText, __( 'Log', 'gemoffload' ), () => showLog( row.id ) ],
												[ Trash2, __( 'Delete', 'gemoffload' ), () => setModal( { type: 'delete', row } ) ],
											].map( ( [ Icon, label, onClick ] ) => (
												<button key={ label } type="button" title={ label } aria-label={ label } className="gemoffload-btn gemoffload-btn--sm gemoffload-btn--outline" onClick={ onClick } disabled={ !! running }>
													<Icon size={ 14 } />
												</button>
											) ) }
										</div>
									</td>
								</tr>
							) ) }
						</tbody>
					</table>
				</div>
			</div>

			<ConfirmModal
				open={ 'delete' === modal?.type }
				danger
				title={ __( 'Delete this backup?', 'gemoffload' ) }
				confirmLabel={ __( 'Delete backup', 'gemoffload' ) }
				onConfirm={ () => call( 'delete', 'backups/delete', { id: modal.row.id } ) }
				onClose={ () => setModal( null ) }
			>
				{ __( 'It is removed from every destination. This can\'t be undone.', 'gemoffload' ) }
			</ConfirmModal>

			<ConfirmModal open={ 'files' === modal?.type } title={ __( 'Download', 'gemoffload' ) } confirmLabel={ __( 'Done', 'gemoffload' ) } onConfirm={ () => {} } onClose={ () => setModal( null ) }>
				<ul className="m-0 flex max-h-[320px] flex-col gap-2 overflow-auto p-0">
					{ modal?.files?.map( ( f ) => (
						<li key={ f.name } className="flex list-none items-center justify-between gap-3">
							<span className="min-w-0 truncate" title={ `SHA-256 ${ f.sha256 }` }>{ f.name } ({ formatBytes( f.size ) })</span>
							<span className="flex shrink-0 gap-2">
								<a href={ f.url }>{ __( 'As stored', 'gemoffload' ) }</a>
								{ f.decrypt && <a href={ f.decrypt }>{ __( 'Decrypted', 'gemoffload' ) }</a> }
							</span>
						</li>
					) ) }
				</ul>
			</ConfirmModal>

			<ConfirmModal open={ 'log' === modal?.type } title={ __( 'Log', 'gemoffload' ) } confirmLabel={ __( 'Done', 'gemoffload' ) } onConfirm={ () => {} } onClose={ () => setModal( null ) }>
				<pre className="m-0 max-h-[360px] overflow-auto whitespace-pre-wrap text-[12px]">{ modal?.log }</pre>
			</ConfirmModal>

			<ConfirmModal
				open={ 'restore' === modal?.type }
				danger
				title={ __( 'Restore this backup', 'gemoffload' ) }
				confirmLabel={ __( 'Restore now', 'gemoffload' ) }
				disabled={ ! modal?.sure || ! modal?.parts?.length }
				onConfirm={ () => startRestore( dispatch, setData, data, { id: modal.row.id, components: modal.parts, destination: modal.destination, safety: modal.safety, passphrase: modal.passphrase, allow_unverified: modal.allow } ) }
				onClose={ () => setModal( null ) }
			>
				{ 'restore' === modal?.type && (
					<div className="flex flex-col gap-3">
						<div>{ sprintf( /* translators: 1: date, 2: site address */ __( 'From %1$s, taken on %2$s. The chosen parts of this site are replaced; changes made since are lost.', 'gemoffload' ), formatDateTime( modal.row.created_at ), modal.row.site ) }</div>
						<div className="grid grid-cols-2 gap-2">
							{ modal.row.components.map( ( c ) => (
								<Check key={ c } checked={ modal.parts.includes( c ) } onChange={ ( on ) => setModal( { ...modal, parts: toggleIn( modal.parts, c, on ) } ) }>{ PARTS[ c ] || c }</Check>
							) ) }
						</div>
						{ modal.row.destinations.length > 1 && (
							<label className="flex items-center gap-2">
								{ __( 'Download from', 'gemoffload' ) }
								<select className="gemoffload-input !w-auto" value={ modal.destination } onChange={ ( e ) => setModal( { ...modal, destination: e.target.value } ) }>
									{ modal.row.destinations.map( ( d ) => <option key={ d } value={ d }>{ names[ d ] || d }</option> ) }
								</select>
							</label>
						) }
						{ modal.row.encrypted && (
							<input type="password" className="gemoffload-input" autoComplete="new-password" placeholder={ config.encryption.has_passphrase ? __( 'Passphrase (empty uses the saved one)', 'gemoffload' ) : __( 'Passphrase', 'gemoffload' ) } value={ modal.passphrase } onChange={ ( e ) => setModal( { ...modal, passphrase: e.target.value } ) } />
						) }
						{ modal.parts.includes( 'database' ) && <Check checked={ modal.safety } onChange={ ( safety ) => setModal( { ...modal, safety } ) }>{ __( 'Back up the current database first (recommended)', 'gemoffload' ) }</Check> }
						{ ( ! modal.row.trusted || ( config.encryption.enabled && ! modal.row.encrypted ) ) && (
							<Check checked={ modal.allow } onChange={ ( allow ) => setModal( { ...modal, allow } ) }>{ __( 'This backup is not protected by encryption. I trust where it was stored.', 'gemoffload' ) }</Check>
						) }
						<Check checked={ modal.sure } onChange={ ( sure ) => setModal( { ...modal, sure } ) }><strong>{ __( 'I understand this replaces data on this site.', 'gemoffload' ) }</strong></Check>
					</div>
				) }
			</ConfirmModal>
		</div>
	);
};

export default BackupList;
