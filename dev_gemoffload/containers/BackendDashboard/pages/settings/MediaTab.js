import React from 'react';
import { __, sprintf } from '@wordpress/i18n';
import GOSToggle from '@GOSComponents/GOSToggle';
import GOSAlert from '@GOSComponents/GOSAlert';
import BackupNotice from '@GOSComponents/BackupNotice';
import { ChoiceCard, SettingRow, SettingsGroup } from './common';

const MediaTab = ( { form, meta, setSetting, onOpenBackups } ) => {
	const s = form.settings;
	const mirrors = s.media.mirror_delete !== false;
	// Keeping cloud copies after a delete needs versioned names.
	const versioned = !! s.media.version_files || ! mirrors;
	const prefix = ( s.custom_path_prefix || '' ).replace( /^\/+|\/+$/g, '' ) || meta.auto_path_prefix;

	return (
		<>
			<BackupNotice onOpenBackups={ onOpenBackups } />

			{ meta.conflicts?.length > 0 && (
				<GOSAlert type="warning" title={ __( 'Media offload is off', 'gemoffload' ) }>
					{ sprintf(
						/* translators: %s: plugin names */
						__( '%s is active and rewrites the same URLs. Deactivate it to offload the media library here.', 'gemoffload' ),
						meta.conflicts.join( ', ' )
					) }
				</GOSAlert>
			) }

			<SettingsGroup id="offload-new">
				<SettingRow
					label={ __( 'Offload new uploads', 'gemoffload' ) }
					description={ __( 'Every new media library file, and every image size WordPress generates, is copied to the cloud in the background. URLs switch to the cloud only once the upload is verified, so a failed upload never shows a broken image.', 'gemoffload' ) }
				>
					<GOSToggle checked={ !! s.media.offload } onChange={ ( v ) => setSetting( [ 'media', 'offload' ], v ) } label={ __( 'Offload new uploads', 'gemoffload' ) } />
				</SettingRow>
			</SettingsGroup>

			<SettingsGroup id="local-files" title={ __( 'Local files', 'gemoffload' ) } description={ __( 'What happens to the copy on this server after a verified upload.', 'gemoffload' ) }>
				<SettingRow stacked>
					<div className="flex w-full flex-col gap-3">
						<ChoiceCard
							name="local_files"
							value="keep"
							checked={ s.media.local_files === 'keep' }
							onChange={ ( v ) => setSetting( [ 'media', 'local_files' ], v ) }
							title={ __( 'Keep local copies (Sync mode)', 'gemoffload' ) }
							badge={ __( 'Recommended', 'gemoffload' ) }
							description={ __( 'The cloud gets a copy, nothing is deleted. No disk space is freed, but every plugin that reads files from disk keeps working.', 'gemoffload' ) }
						/>
						<ChoiceCard
							name="local_files"
							value="remove_sizes"
							checked={ s.media.local_files === 'remove_sizes' }
							onChange={ ( v ) => setSetting( [ 'media', 'local_files' ], v ) }
							title={ __( 'Remove generated sizes', 'gemoffload' ) }
							description={ __( 'Deletes thumbnails and other generated sizes; originals stay as a backup. Most of the disk saving, very little risk.', 'gemoffload' ) }
						/>
						<ChoiceCard
							name="local_files"
							value="remove_all"
							checked={ s.media.local_files === 'remove_all' }
							onChange={ ( v ) => setSetting( [ 'media', 'local_files' ], v ) }
							title={ __( 'Remove all local files (Offload mode)', 'gemoffload' ) }
							description={ __( 'Deletes every local copy. When the image editor, thumbnail regeneration or another plugin needs a file, it is downloaded back automatically for a day.', 'gemoffload' ) }
						/>
					</div>
				</SettingRow>
			</SettingsGroup>

			<SettingsGroup id="mirror-delete" title={ __( 'Deleting and replacing', 'gemoffload' ) }>
				<SettingRow
					label={ __( 'Delete the cloud copy too', 'gemoffload' ) }
					description={
						mirrors
							? __( 'Deleting a file in the media library also deletes it from the bucket.', 'gemoffload' )
							: __( 'The cloud copy stays when you delete a file. GemOffload stops listing it, a public copy stays open at its address, and you remove it in your bucket yourself.', 'gemoffload' )
					}
				>
					<GOSToggle checked={ mirrors } onChange={ ( v ) => setSetting( [ 'media', 'mirror_delete' ], v ) } label={ __( 'Delete the cloud copy too', 'gemoffload' ) } />
				</SettingRow>
				<SettingRow
					id="version-files"
					label={ __( 'Version every upload', 'gemoffload' ) }
					description={
						<>
							{ __( 'Puts each new public file in a folder named after its contents, so a CDN never serves an old file under a reused name. Files already stored keep their addresses.', 'gemoffload' ) }
							{ ! mirrors && <>{ ' ' }{ __( 'Always on while cloud copies are kept, so a new upload never overwrites one.', 'gemoffload' ) }</> }
						</>
					}
				>
					<GOSToggle checked={ versioned } disabled={ ! mirrors } onChange={ ( v ) => setSetting( [ 'media', 'version_files' ], v ) } label={ __( 'Version every upload', 'gemoffload' ) } />
				</SettingRow>
			</SettingsGroup>

			<SettingsGroup id="path-prefix">
				<SettingRow
					input
					label={ __( 'Path prefix', 'gemoffload' ) }
					htmlFor="gemoffload-f-path-prefix"
					badge={
						! s.custom_path_prefix && (
							<span className="rounded-full bg-[var(--gemoffload-secondary-color)] px-2 py-0.5 text-[11px] font-medium text-[var(--gemoffload-font-secondary-color)]">
								{ __( 'Automatic', 'gemoffload' ) }
							</span>
						)
					}
					description={
						<>
							{ __( 'The folder public files start with. Leave it empty to mirror the uploads folder. A new folder applies to new files only; stored files stay where they are.', 'gemoffload' ) }{ ' ' }
							<code className="gemoffload-code">{ `${ prefix }/2026/10/${ versioned ? '3f9a1c20de/' : '' }photo.jpg` }</code>
						</>
					}
				>
					<input
						id="gemoffload-f-path-prefix"
						className="gemoffload-input"
						value={ s.custom_path_prefix || '' }
						placeholder={ meta.auto_path_prefix }
						onChange={ ( e ) => setSetting( [ 'custom_path_prefix' ], e.target.value.replace( /[^A-Za-z0-9/_.-]/g, '' ) ) }
					/>
				</SettingRow>
			</SettingsGroup>

			<GOSAlert type="info" title={ __( 'Private media', 'gemoffload' ) }>
				{ __( 'Any media library file can be marked “Private” in its attachment details. It then moves to the private bucket and is served through a signed URL to logged-in users who can read it.', 'gemoffload' ) }
			</GOSAlert>
		</>
	);
};

export default MediaTab;
