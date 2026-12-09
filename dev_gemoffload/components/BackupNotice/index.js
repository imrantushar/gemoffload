import React, { useEffect } from 'react';
import { useDispatch, useSelector } from 'react-redux';
import { __ } from '@wordpress/i18n';
import GOSAlert from '@GOSComponents/GOSAlert';
import { getStatus } from '@GOSRedux/Slices/statusSlice/statusSlice';

export const BACKUPS_URL = 'admin.php?page=gemoffload-settings&tab=backups';

/**
 * A warning until backups are set up: storage chosen, and a schedule or a
 * backup made (or another plugin making them). It reads the backup state itself
 * and looks again whenever it appears, so it clears as soon as backups are in
 * place. It says nothing about how recent the last backup is: an action that
 * moves data asks about that when it is started.
 *
 * @param {Object}   props
 * @param {string}   [props.title]          Heading.
 * @param {string}   [props.className]      Spacing around the warning, applied only while it shows.
 * @param {Function} [props.onOpenBackups]  Opens the Backups screen in place; without it the notice links there.
 */
const BackupNotice = ( { title, className, onOpenBackups } ) => {
	const dispatch = useDispatch();
	const backup = useSelector( ( state ) => state.status.data?.backup );

	useEffect( () => {
		dispatch( getStatus() );
	}, [ dispatch ] );

	// Backups are in place (or another plugin makes them): nothing to set up.
	if ( ! backup || backup.set_up ) {
		return null;
	}

	const label = backup.has_destination ? __( 'Back up now', 'gemoffload' ) : __( 'Set up backups', 'gemoffload' );
	const action = onOpenBackups ? (
		<button type="button" className="gemoffload-btn gemoffload-btn--outline gemoffload-btn--sm" onClick={ onOpenBackups }>
			{ label }
		</button>
	) : (
		<a className="gemoffload-btn gemoffload-btn--outline gemoffload-btn--sm" href={ BACKUPS_URL }>
			{ label }
		</a>
	);

	return (
		<div className={ className }>
			<GOSAlert type="warning" title={ title || __( 'Back up this site first', 'gemoffload' ) } action={ action }>
				{ __( 'GemOffload moves files off this server, changes their addresses in the database and can remove the copies here. A recent backup of the database and the uploads is how you recover if something goes wrong.', 'gemoffload' ) }{ ' ' }
				<strong>{ backup.reason }</strong>
				{ backup.blocker ? ` ${ backup.blocker }` : '' }
			</GOSAlert>
		</div>
	);
};

export default BackupNotice;
