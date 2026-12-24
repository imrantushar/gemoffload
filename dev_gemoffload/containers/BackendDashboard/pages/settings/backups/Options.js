import React, { useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import Field from '@GOSComponents/Field';
import GOSAlert from '@GOSComponents/GOSAlert';
import GOSSelect from '@GOSComponents/GOSSelect';
import GOSToggle from '@GOSComponents/GOSToggle';
import { formatDateTime, notify } from '@GOSUtils/helper';
import { SectionTitle } from '../common';
import { Card, Check, SEALED, offeredParts, request, toggleIn } from './shared';

const FREQUENCIES = [
	[ 'manual', __( 'Only by hand', 'gemoffload' ) ],
	[ 'hourly', __( 'Every hour', 'gemoffload' ) ],
	[ '6hours', __( 'Every 6 hours', 'gemoffload' ) ],
	[ '12hours', __( 'Every 12 hours', 'gemoffload' ) ],
	[ 'daily', __( 'Every day', 'gemoffload' ) ],
	[ 'weekly', __( 'Every week', 'gemoffload' ) ],
	[ 'fortnightly', __( 'Every two weeks', 'gemoffload' ) ],
	[ 'monthly', __( 'Every month', 'gemoffload' ) ],
].map( ( [ value, label ] ) => ( { value, label } ) );

const Row = ( { checked, onChange, title, children } ) => (
	<div className="flex items-start justify-between gap-6">
		<div>
			<div className="text-[14px] font-semibold">{ title }</div>
			{ children && <p className="mt-1 text-[13px] text-[var(--gemoffload-font-secondary-color)]">{ children }</p> }
		</div>
		<GOSToggle checked={ !! checked } onChange={ onChange } label={ title } />
	</div>
);

/** What happens to earlier scheduled backups when a new one is saved. */
const ReplaceChoice = ( { kind, rule, onChange } ) => {
	const options = [
		[ false, __( 'Keep earlier backups', 'gemoffload' ), __( 'Old ones are removed only by the limits under "How long to keep backups".', 'gemoffload' ) ],
		[ true, __( 'Replace the previous backup', 'gemoffload' ), 'database' === kind
			? __( 'Earlier scheduled database backups are deleted.', 'gemoffload' )
			: __( 'Earlier scheduled file backups are deleted.', 'gemoffload' ) ],
	];
	return (
		<fieldset className="m-0 flex flex-col gap-2 border-0 p-0">
			<legend className="gemoffload-label mb-2 p-0">{ __( 'When a new backup is saved', 'gemoffload' ) }</legend>
			{ options.map( ( [ value, title, help ] ) => (
				<label key={ title } className="flex cursor-pointer items-start gap-2 text-[13px] text-[var(--gemoffload-font-color)]">
					<input type="radio" name={ `gemoffload-replace-${ kind }` } className="mt-[2px]" checked={ !! rule.replace === value } onChange={ () => onChange( value ) } />
					<span>
						{ title }
						<span className="block text-[12px] text-[var(--gemoffload-text-muted)]">{ help }</span>
					</span>
				</label>
			) ) }
			{ rule.replace && (
				<GOSAlert type="warning">
					{ __( 'Only the latest scheduled backup stays: if a problem goes unnoticed until after the next run, the good copy is already gone. The old backup is deleted from every destination, and only after the new one is stored on all of them. Manual and pre-update backups are not replaced.', 'gemoffload' ) }
					{ 'files' === kind && rule.incremental && ` ${ __( 'With incremental backups, the old set is deleted after the next full backup.', 'gemoffload' ) }` }
				</GOSAlert>
			) }
		</fieldset>
	);
};

const lines = ( text ) => text.split( '\n' ).map( ( s ) => s.trim() ).filter( Boolean );

const Options = ( { data, setData, dispatch } ) => {
	const c = data.config;
	const [ form, setForm ] = useState( () => ( {
		schedule: c.schedule,
		components: c.components,
		include_offloaded: c.include_offloaded,
		exclude: c.exclude.join( '\n' ),
		exclude_tables: c.exclude_tables.join( '\n' ),
		retention: c.retention,
		notify: c.notify,
		before_updates: c.before_updates,
		split_mb: c.split_mb,
		encryption: { enabled: c.encryption.enabled, passphrase: '', again: '' },
	} ) );
	const [ saving, setSaving ] = useState( false );
	const set = ( key, value ) => setForm( ( f ) => ( { ...f, [ key ]: value } ) );
	const schedule = ( kind, key, value ) => set( 'schedule', { ...form.schedule, [ kind ]: { ...form.schedule[ kind ], [ key ]: value } } );
	const enc = form.encryption;
	const mismatch = enc.passphrase !== enc.again;

	const save = async () => {
		setSaving( true );
		const res = await request( dispatch, 'post', 'backups/config', {
			...form,
			exclude: lines( form.exclude ),
			exclude_tables: lines( form.exclude_tables ),
			encryption: { enabled: enc.enabled, passphrase: enc.passphrase },
		} );
		setSaving( false );
		if ( res ) {
			setData( res );
			setForm( ( f ) => ( { ...f, encryption: { ...f.encryption, passphrase: '', again: '' } } ) );
			notify( dispatch, __( 'Backup settings saved.', 'gemoffload' ) );
		}
	};

	return (
		<div className="flex flex-col gap-8">
			<div className="flex flex-col gap-3">
				<SectionTitle title={ __( 'Schedule', 'gemoffload' ) } description={ __( 'Times use the site\'s timezone. Schedules run through WP-Cron: on a quiet site, add a server cron job.', 'gemoffload' ) } />
				{ [ [ 'database', __( 'Database', 'gemoffload' ) ], [ 'files', __( 'Files', 'gemoffload' ) ] ].map( ( [ kind, label ] ) => (
					<Card key={ kind } className="flex flex-col gap-3">
						<div className="flex flex-wrap items-end gap-4">
							<Field label={ label }>
								<GOSSelect width={ 220 } value={ form.schedule[ kind ].frequency } options={ FREQUENCIES } onChange={ ( v ) => schedule( kind, 'frequency', v ) } />
							</Field>
							{ [ 'daily', 'weekly', 'fortnightly', 'monthly' ].includes( form.schedule[ kind ].frequency ) && (
								<Field label={ __( 'At', 'gemoffload' ) }>
									<input type="time" className="gemoffload-input" value={ form.schedule[ kind ].time } onChange={ ( e ) => schedule( kind, 'time', e.target.value ) } />
								</Field>
							) }
							{ data.next[ kind ] && <span className="pb-2 text-[12px] text-[var(--gemoffload-text-muted)]">{ sprintf( /* translators: %s: date */ __( 'Next: %s', 'gemoffload' ), formatDateTime( data.next[ kind ] ) ) }</span> }
						</div>
						{ 'files' === kind && (
							<div className="flex flex-wrap items-center gap-3">
								<Check checked={ form.schedule.files.incremental } onChange={ ( v ) => schedule( 'files', 'incremental', v ) }>{ __( 'Incremental between full backups', 'gemoffload' ) }</Check>
								{ form.schedule.files.incremental && (
									<label className="flex items-center gap-2 text-[13px]">
										{ __( 'A full one every', 'gemoffload' ) }
										<input type="number" min="2" max="60" className="gemoffload-input !w-[80px]" value={ form.schedule.files.full_every } onChange={ ( e ) => schedule( 'files', 'full_every', Number( e.target.value ) ) } />
										{ __( 'runs', 'gemoffload' ) }
									</label>
								) }
							</div>
						) }
						{ 'manual' !== form.schedule[ kind ].frequency && (
							<ReplaceChoice kind={ kind } rule={ form.schedule[ kind ] } onChange={ ( v ) => schedule( kind, 'replace', v ) } />
						) }
					</Card>
				) ) }
				<Row title={ __( 'Back up the database before updates', 'gemoffload' ) } checked={ form.before_updates } onChange={ ( v ) => set( 'before_updates', v ) }>
					{ __( 'Runs before WordPress, plugin or theme updates installed from the admin.', 'gemoffload' ) }
				</Row>
			</div>

			<div className="flex flex-col gap-3">
				<SectionTitle title={ __( 'Encryption', 'gemoffload' ) } description={ __( 'AES-256-GCM with a key made from your passphrase (PBKDF2-SHA256). Files are encrypted before they leave this server.', 'gemoffload' ) } />
				{ ! data.encryption && <GOSAlert type="error">{ __( 'This server\'s PHP cannot encrypt (OpenSSL is missing).', 'gemoffload' ) }</GOSAlert> }
				<Row title={ __( 'Encrypt backups', 'gemoffload' ) } checked={ enc.enabled } onChange={ ( enabled ) => set( 'encryption', { ...enc, enabled } ) } />
				{ enc.enabled && (
					<>
						{ c.encryption.constant ? (
							<GOSAlert type="info">{ __( 'The passphrase is set in wp-config.php.', 'gemoffload' ) }</GOSAlert>
						) : (
							<div className="grid grid-cols-1 gap-4 md:grid-cols-2">
								<Field label={ c.encryption.has_passphrase ? __( 'New passphrase (empty keeps the current one)', 'gemoffload' ) : __( 'Passphrase', 'gemoffload' ) } help={ __( 'At least 12 characters.', 'gemoffload' ) }>
									<input type="password" autoComplete="new-password" className="gemoffload-input" value={ enc.passphrase } onChange={ ( e ) => set( 'encryption', { ...enc, passphrase: e.target.value } ) } />
								</Field>
								<Field label={ __( 'Repeat it', 'gemoffload' ) } help={ mismatch ? __( 'The two do not match.', 'gemoffload' ) : '' }>
									<input type="password" autoComplete="new-password" className="gemoffload-input" value={ enc.again } onChange={ ( e ) => set( 'encryption', { ...enc, again: e.target.value } ) } />
								</Field>
							</div>
						) }
						<GOSAlert type="warning">{ __( 'Write the passphrase down somewhere outside this site. Without it, an encrypted backup cannot be restored by anyone. Older backups keep the passphrase they were made with.', 'gemoffload' ) }</GOSAlert>
					</>
				) }
			</div>

			<div className="flex flex-col gap-3">
				<SectionTitle title={ __( 'What to back up', 'gemoffload' ) } description={ __( 'Used by schedules, and ticked by default for manual backups.', 'gemoffload' ) } />
				<div className="grid grid-cols-1 gap-2 md:grid-cols-3">
					{ offeredParts( data, form.components ).map( ( [ key, label ] ) => (
						<Check key={ key } checked={ form.components.includes( key ) } onChange={ ( on ) => set( 'components', toggleIn( form.components, key, on ) ) }>
							{ label }
							{ SEALED.includes( key ) && ! form.encryption.enabled && <span className="block text-[12px] text-[var(--gemoffload-text-muted)]">{ __( 'Needs encryption', 'gemoffload' ) }</span> }
						</Check>
					) ) }
				</div>
				<Check checked={ form.include_offloaded } onChange={ ( v ) => set( 'include_offloaded', v ) }>{ __( 'Include media that was removed from this server (downloaded from the bucket into the backup)', 'gemoffload' ) }</Check>
				<div className="grid grid-cols-1 gap-4 md:grid-cols-2">
					<Field label={ __( 'Files and folders to leave out', 'gemoffload' ) } help={ __( 'One per line. * matches anything. A name matches in every folder; start with / to match only at the top, such as /cache.', 'gemoffload' ) }>
						<textarea className="gemoffload-input !h-[110px]" value={ form.exclude } onChange={ ( e ) => set( 'exclude', e.target.value ) } />
					</Field>
					<Field label={ __( 'Database tables to leave out', 'gemoffload' ) } help={ __( 'One per line, for example wp_*_log.', 'gemoffload' ) }>
						<textarea className="gemoffload-input !h-[110px]" value={ form.exclude_tables } onChange={ ( e ) => set( 'exclude_tables', e.target.value ) } />
					</Field>
					<Field label={ __( 'Split archives at (MB)', 'gemoffload' ) } help={ __( 'Lower this if the server runs out of time.', 'gemoffload' ) }>
						<input type="number" min="25" max="4000" className="gemoffload-input" value={ form.split_mb } onChange={ ( e ) => set( 'split_mb', Number( e.target.value ) ) } />
					</Field>
				</div>
			</div>

			<div className="flex flex-col gap-3">
				<SectionTitle title={ __( 'How long to keep backups', 'gemoffload' ) } description={ __( '0 means no limit. The newest database and file backups always stay, as does anything an incremental backup needs.', 'gemoffload' ) } />
				<div className="grid grid-cols-1 gap-4 md:grid-cols-2">
					{ [ [ 'keep_count', __( 'Number of backups', 'gemoffload' ) ], [ 'keep_days', __( 'Days', 'gemoffload' ) ] ].map( ( [ key, label ] ) => (
						<Field key={ key } label={ label }>
							<input type="number" min="0" className="gemoffload-input" value={ form.retention[ key ] } onChange={ ( e ) => set( 'retention', { ...form.retention, [ key ]: Number( e.target.value ) } ) } />
						</Field>
					) ) }
				</div>
			</div>

			<div className="flex flex-col gap-3">
				<SectionTitle title={ __( 'Notifications', 'gemoffload' ) } />
				<div className="grid grid-cols-1 gap-4 md:grid-cols-2">
					<Field label={ __( 'Email to', 'gemoffload' ) } help={ __( 'Empty uses the site\'s admin email. Separate several with commas.', 'gemoffload' ) }>
						<input className="gemoffload-input" value={ form.notify.email } onChange={ ( e ) => set( 'notify', { ...form.notify, email: e.target.value } ) } />
					</Field>
					<Field label={ __( 'Webhook (Slack or compatible)', 'gemoffload' ) } help={ __( 'An https address.', 'gemoffload' ) }>
						<input className="gemoffload-input" value={ form.notify.webhook } onChange={ ( e ) => set( 'notify', { ...form.notify, webhook: e.target.value } ) } />
					</Field>
				</div>
				<Check checked={ form.notify.on_failure } onChange={ ( v ) => set( 'notify', { ...form.notify, on_failure: v } ) }>{ __( 'When a backup fails', 'gemoffload' ) }</Check>
				<Check checked={ form.notify.on_success } onChange={ ( v ) => set( 'notify', { ...form.notify, on_success: v } ) }>{ __( 'When a backup succeeds', 'gemoffload' ) }</Check>
			</div>

			<div className="flex justify-end">
				<button type="button" className="gemoffload-btn gemoffload-btn--primary" disabled={ saving || ( enc.enabled && mismatch ) } onClick={ save }>
					{ saving ? __( 'Saving…', 'gemoffload' ) : __( 'Save backup settings', 'gemoffload' ) }
				</button>
			</div>
		</div>
	);
};

export default Options;
