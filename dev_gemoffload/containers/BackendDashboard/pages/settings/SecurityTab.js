import React from 'react';
import { __ } from '@wordpress/i18n';
import { ChoiceCard, SettingRow, SettingsGroup } from './common';

const TTL_PRESETS = [
	[ 60, __( '1 minute', 'gemoffload' ) ],
	[ 300, __( '5 minutes', 'gemoffload' ) ],
	[ 900, __( '15 minutes', 'gemoffload' ) ],
	[ 3600, __( '1 hour', 'gemoffload' ) ],
	[ 86400, __( '1 day', 'gemoffload' ) ],
];

const SecurityTab = ( { form, setSetting } ) => {
	const s = form.settings;
	return (
		<>
			<SettingsGroup id="signed-ttl" title={ __( 'Signed URL lifetime', 'gemoffload' ) }>
				<SettingRow
					input
					label={ __( 'Lifetime', 'gemoffload' ) }
					htmlFor="gemoffload-f-signed-ttl"
					description={ __( 'A signed URL is created at the moment of the click, after the access check, and is never printed into a page. The signature is checked when the download starts, so a long download that starts in time still finishes.', 'gemoffload' ) }
				>
					<div className="relative">
						<input
							id="gemoffload-f-signed-ttl"
							className="gemoffload-input !pr-[72px]"
							type="number"
							min="1"
							max="604800"
							value={ s.signed_url_ttl }
							onChange={ ( e ) => setSetting( [ 'signed_url_ttl' ], Math.max( 1, Math.min( 604800, parseInt( e.target.value || '0', 10 ) || 1 ) ) ) }
						/>
						<span className="pointer-events-none absolute right-3 top-1/2 -translate-y-1/2 text-[13px] text-[var(--gemoffload-text-muted)]">
							{ __( 'seconds', 'gemoffload' ) }
						</span>
					</div>
				</SettingRow>
				<SettingRow
					stacked
					label={ __( 'Common lifetimes', 'gemoffload' ) }
					description={ __( '1 to 604,800 seconds (7 days). Default 300 (5 minutes). Video and audio links always last at least 4 hours, so a long lesson keeps playing.', 'gemoffload' ) }
				>
					<div className="gemoffload-segmented" role="group" aria-label={ __( 'Common lifetimes', 'gemoffload' ) }>
						{ TTL_PRESETS.map( ( [ value, label ] ) => (
							<button
								key={ value }
								type="button"
								aria-pressed={ s.signed_url_ttl === value }
								className={ s.signed_url_ttl === value ? 'is-active' : '' }
								onClick={ () => setSetting( [ 'signed_url_ttl' ], value ) }
							>
								{ label }
							</button>
						) ) }
					</div>
				</SettingRow>
			</SettingsGroup>

			<SettingsGroup id="private-delivery" title={ __( 'Private file delivery', 'gemoffload' ) }>
				<SettingRow stacked>
					<div className="flex w-full flex-col gap-3">
						<ChoiceCard
							name="private_delivery"
							value="redirect"
							checked={ s.private_delivery === 'redirect' }
							onChange={ ( v ) => setSetting( [ 'private_delivery' ], v ) }
							title={ __( 'Redirect to a signed URL', 'gemoffload' ) }
							badge={ __( 'Recommended', 'gemoffload' ) }
							description={ __( 'The browser downloads straight from the bucket. No load on this server.', 'gemoffload' ) }
						/>
						<ChoiceCard
							name="private_delivery"
							value="stream"
							checked={ s.private_delivery === 'stream' }
							onChange={ ( v ) => setSetting( [ 'private_delivery' ], v ) }
							title={ __( 'Stream through this server', 'gemoffload' ) }
							description={ __( 'For networks that block redirects to the storage provider. Supports resumable downloads, but every byte passes through PHP.', 'gemoffload' ) }
						/>
					</div>
				</SettingRow>
			</SettingsGroup>
		</>
	);
};

export default SecurityTab;
