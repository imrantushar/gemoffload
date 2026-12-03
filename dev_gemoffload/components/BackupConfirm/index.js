import React, { useEffect, useState } from 'react';
import { useDispatch } from 'react-redux';
import { __ } from '@wordpress/i18n';
import ConfirmModal from '@GOSComponents/ConfirmModal';
import { BACKUPS_URL } from '@GOSComponents/BackupNotice';
import { runTool } from '@GOSRedux/Slices/statusSlice/statusSlice';

/**
 * Asked when the server holds an action back because there is no recent
 * backup: it says what is missing and lets the person go and make one, or
 * continue after confirming they have a backup of their own.
 *
 * @param {Object}   props
 * @param {boolean}  props.open
 * @param {Object}   props.backup          The status the server answered with.
 * @param {string}   props.what            What is about to happen, one sentence.
 * @param {Function} props.onConfirm       Run the action again, acknowledged.
 * @param {Function} props.onClose
 * @param {Function} [props.onOpenBackups] Opens the Backups screen in place; without it the dialog links there.
 */
const BackupConfirm = ( { open, backup, what, onConfirm, onClose, onOpenBackups } ) => {
	const [ ack, setAck ] = useState( false );

	useEffect( () => {
		if ( ! open ) {
			setAck( false );
		}
	}, [ open ] );

	return (
		<ConfirmModal
			open={ open }
			danger
			title={ __( 'Back up the site first', 'gemoffload' ) }
			confirmLabel={ __( 'Continue without a GemOffload backup', 'gemoffload' ) }
			disabled={ ! ack }
			onConfirm={ onConfirm }
			onClose={ onClose }
		>
			<p className="mt-0">{ what }</p>
			<p>
				<strong className="text-[var(--gemoffload-font-color)]">{ backup?.reason }</strong>
			</p>
			<p>
				{ __( 'A backup of the database and the uploads is what lets you recover if something goes wrong. Make one first, then come back.', 'gemoffload' ) }{ ' ' }
				{ onOpenBackups ? (
					<button type="button" className="border-0 bg-transparent p-0 text-[var(--gemoffload-primary)] underline" onClick={ onOpenBackups }>
						{ __( 'Open Backups', 'gemoffload' ) }
					</button>
				) : (
					<a href={ BACKUPS_URL } className="text-[var(--gemoffload-primary)] underline">
						{ __( 'Open Backups', 'gemoffload' ) }
					</a>
				) }
			</p>
			<label className="mt-4 flex items-start gap-2 text-[var(--gemoffload-font-color)]">
				<input type="checkbox" className="mt-1" checked={ ack } onChange={ ( e ) => setAck( e.target.checked ) } />
				<span>{ __( 'I have a recent backup of my own that I can restore.', 'gemoffload' ) }</span>
			</label>
		</ConfirmModal>
	);
};

/**
 * Run a Tools action. When the server holds it back for want of a recent
 * backup, ask first and run it again acknowledged.
 *
 * @param {string} what What the action does, one sentence, for the dialog.
 * @return {Array} [ run( path, body ), dialog ]: render the dialog once on the page.
 */
export const useGuardedTool = ( what ) => {
	const dispatch = useDispatch();
	const [ ask, setAsk ] = useState( null );

	const run = async ( path, body = {} ) => {
		const res = await dispatch( runTool( { path, body } ) );
		if ( res.error && res.payload?.code === 'gemoffload_backup_needed' ) {
			setAsk( { path, body, backup: res.payload.backup } );
		}
		return res;
	};

	const dialog = (
		<BackupConfirm
			open={ !! ask }
			backup={ ask?.backup }
			what={ what }
			onConfirm={ () => run( ask.path, { ...ask.body, acknowledge_backup: true } ) }
			onClose={ () => setAsk( null ) }
		/>
	);

	return [ run, dialog ];
};

export default BackupConfirm;
