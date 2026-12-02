import React, { useState } from 'react';
import { useDispatch } from 'react-redux';
import { __, sprintf } from '@wordpress/i18n';
import { CheckCircle2, XCircle, PlugZap, Loader2, Eye, EyeOff, RefreshCw } from 'lucide-react';
import GOSToggle from '@GOSComponents/GOSToggle';
import GOSAlert from '@GOSComponents/GOSAlert';
import BackupNotice from '@GOSComponents/BackupNotice';
import { API, namespace, errorMessage, notify } from '@GOSUtils/helper';
import CodeBlock from '@GOSComponents/CodeBlock';
import { SettingRow, SettingsGroup, defines } from './common';
import GOSSelect from '@GOSComponents/GOSSelect';
import SetupGuide from './SetupGuide';

const AWS_REGIONS = [
	'us-east-1', 'us-east-2', 'us-west-1', 'us-west-2', 'ca-central-1', 'sa-east-1',
	'eu-west-1', 'eu-west-2', 'eu-west-3', 'eu-central-1', 'eu-central-2', 'eu-north-1', 'eu-south-1', 'eu-south-2',
	'ap-south-1', 'ap-south-2', 'ap-southeast-1', 'ap-southeast-2', 'ap-southeast-3', 'ap-northeast-1', 'ap-northeast-2', 'ap-northeast-3',
	'me-south-1', 'me-central-1', 'af-south-1', 'il-central-1',
];

/** 32 random bytes, base64: a key for GEMOFFLOAD_KEY, made in the browser. */
const randomKey = () => {
	const bytes = new Uint8Array( 32 );
	window.crypto.getRandomValues( bytes );
	return window.btoa( String.fromCharCode( ...bytes ) );
};

const STEP_LABELS = {
	put: __( 'Upload a probe file', 'gemoffload' ),
	head: __( 'Read it back', 'gemoffload' ),
	delete: __( 'Delete it', 'gemoffload' ),
	private: __( 'Refuse reading without a key', 'gemoffload' ),
};

const ProviderCard = ( { provider, active, onSelect, disabled } ) => (
	<button
		type="button"
		disabled={ disabled }
		onClick={ () => onSelect( provider.key ) }
		className={ `flex flex-col items-start gap-1 rounded-[8px] border p-4 text-left transition-colors ${
			active ? 'border-[var(--gemoffload-primary)] bg-[var(--gemoffload-second-primary)]' : 'border-[var(--gemoffload-border-color)] hover:bg-[var(--gemoffload-secondary-color)]'
		}` }
		style={ { borderWidth: active ? 2 : 1 } }
	>
		<span className={ `text-[14px] font-semibold ${ active ? 'text-[var(--gemoffload-primary)]' : 'text-[var(--gemoffload-font-color)]' }` }>{ provider.label }</span>
		<span className="text-[12px] leading-[1.45] text-[var(--gemoffload-font-secondary-color)]">{ provider.description }</span>
	</button>
);

const TestResult = ( { result } ) => {
	const { role, report } = result;
	return (
		<div className="rounded-[8px] border border-[var(--gemoffload-border-color)] p-4">
			<div className="mb-3 flex items-center justify-between gap-3">
				<div className="text-[13px] font-semibold">
					{ role === 'private' ? __( 'Private bucket', 'gemoffload' ) : __( 'Public bucket', 'gemoffload' ) }
					<code className="gemoffload-code ml-2">{ report.bucket }</code>
				</div>
				{ report.ok ? (
					<span className="inline-flex items-center gap-1 text-[13px] font-medium text-[var(--gemoffload-success)]">
						<CheckCircle2 size={ 16 } /> { __( 'Works', 'gemoffload' ) }
					</span>
				) : (
					<span className="inline-flex items-center gap-1 text-[13px] font-medium text-[var(--gemoffload-danger)]">
						<XCircle size={ 16 } /> { __( 'Failed', 'gemoffload' ) }
					</span>
				) }
			</div>
			<ul className="flex flex-col gap-1.5">
				{ report.steps.map( ( step ) => (
					<li key={ step.name } className="flex items-center justify-between text-[13px]">
						<span className="flex items-center gap-2">
							{ step.ok ? <CheckCircle2 size={ 14 } className="text-[var(--gemoffload-success)]" /> : <XCircle size={ 14 } className="text-[var(--gemoffload-danger)]" /> }
							{ STEP_LABELS[ step.name ] || step.name }
						</span>
						<span className="text-[12px] text-[var(--gemoffload-text-muted)]">{ step.ms } ms</span>
					</li>
				) ) }
			</ul>
			{ report.error && (
				<div className="mt-3">
					<GOSAlert type="error" title={ report.error.code }>
						{ report.error.message }
						{ report.error.hint && <div className="mt-1 font-medium">{ report.error.hint }</div> }
					</GOSAlert>
				</div>
			) }
			{ report.clock_warning && (
				<div className="mt-3">
					<GOSAlert type="warning">{ report.clock_warning }</GOSAlert>
				</div>
			) }
		</div>
	);
};

const ConnectionTab = ( { form, meta, setSetting, setCredential, setProvider, isDirty, onOpenBackups } ) => {
	const dispatch = useDispatch();
	const [ testing, setTesting ] = useState( false );
	const [ results, setResults ] = useState( null );
	const [ showSecret, setShowSecret ] = useState( false );

	const s = form.settings;
	const c = form.credentials;
	const locked = meta.credentials.locked || {};
	const provider = s.provider;

	const [ encKey, setEncKey ] = useState( randomKey );

	const test = async () => {
		setTesting( true );
		setResults( null );
		try {
			const res = await API.post( `${ namespace }connection/test`, { settings: s, credentials: c } );
			setResults( res.data );
			if ( res.data.message ) {
				notify( dispatch, res.data.message, 'warning' );
			}
		} catch ( e ) {
			notify( dispatch, errorMessage( e ), 'error' );
		} finally {
			setTesting( false );
		}
	};

	const endpointText =
		provider === 'r2'
			? __( 'The endpoint is built from your account ID: https://<account_id>.r2.cloudflarestorage.com.', 'gemoffload' )
			: provider === 'aws'
				? __( 'The region is part of every signature; a wrong one fails with “signature does not match”.', 'gemoffload' )
				: __( 'Any service that speaks the S3 API with SigV4 signing.', 'gemoffload' );

	// Where the account ID and keys are kept: saved with the settings.
	const keep = s.keys_in === 'wp_config' ? 'config' : 'database';
	const present = meta.credentials.constants_present || {};
	const required = provider === 'r2' ? [ 'account_id', 'access_key_id', 'secret_access_key' ] : [ 'access_key_id', 'secret_access_key' ];
	const CONSTANT_NAMES = { account_id: 'GEMOFFLOAD_ACCOUNT_ID', access_key_id: 'GEMOFFLOAD_ACCESS_KEY_ID', secret_access_key: 'GEMOFFLOAD_SECRET_ACCESS_KEY' };
	const missing = required.filter( ( field ) => ! present[ field ] ).map( ( field ) => CONSTANT_NAMES[ field ] );

	// Moving from wp-config.php to the database starts the fields empty: what
	// they held came from the constants and is not stored anywhere else.
	const chooseKeep = ( value ) => {
		if ( value === 'database' && meta.settings?.keys_in === 'wp_config' ) {
			setCredential( 'access_key_id', '' );
			setCredential( 'secret_access_key', '' );
			setSetting( [ 'endpoint', 'account_id' ], '' );
		}
		setSetting( [ 'keys_in' ], value === 'config' ? 'wp_config' : 'database' );
	};

	const configSnippet = `// GemOffload connection, kept out of the database.\n${ defines( [
		[ 'GEMOFFLOAD_PROVIDER', s.provider, 'r2, aws or custom' ],
		...( s.provider === 'r2' ? [ [ 'GEMOFFLOAD_ACCOUNT_ID', s.endpoint.account_id || 'your-account-id', 'Cloudflare R2 only' ] ] : [] ),
		[ 'GEMOFFLOAD_ACCESS_KEY_ID', c.access_key_id || 'your-access-key-id' ],
		[ 'GEMOFFLOAD_SECRET_ACCESS_KEY', 'your-secret-access-key', 'shown only once by your provider' ],
	] ) }`;

	const keySnippet = `// Encryption key for secrets stored in the database. Keep it private.\n${ defines( [ [ 'GEMOFFLOAD_KEY', encKey ] ] ) }`;

	const keyText =
		provider === 'r2'
			? __( 'Create an R2 API token with “Object Read & Write”, scoped to your buckets.', 'gemoffload' )
			: provider === 'aws'
				? __( 'Use an IAM user limited to s3:GetObject, s3:PutObject, s3:DeleteObject and s3:ListBucket on your buckets.', 'gemoffload' )
				: __( 'A key from your storage service that can read, write, list and delete objects in both buckets.', 'gemoffload' );

	return (
		<>
			<BackupNotice title={ __( 'Set up backups before you connect', 'gemoffload' ) } onOpenBackups={ onOpenBackups } />

			<SettingsGroup id="cloud-storage">
				<SettingRow
					label={ __( 'Cloud storage', 'gemoffload' ) }
					description={ __( 'When off, nothing uploads and every URL points at this server again. Stored objects are kept.', 'gemoffload' ) }
				>
					<GOSToggle checked={ !! s.enabled } onChange={ ( v ) => setSetting( [ 'enabled' ], v ) } label={ __( 'Cloud storage', 'gemoffload' ) } />
				</SettingRow>
			</SettingsGroup>

			{ meta.credentials.needs_reentry && (
				<GOSAlert type="warning" title={ __( 'Re-enter your secret key', 'gemoffload' ) }>
					{ __( 'The stored secret can\'t be decrypted because the WordPress salts changed.', 'gemoffload' ) }
				</GOSAlert>
			) }

			<SettingsGroup id="provider" title={ __( 'Provider', 'gemoffload' ) }>
				<SettingRow stacked>
					<div className="grid w-full grid-cols-1 gap-3 md:grid-cols-3">
						{ meta.providers.map( ( p ) => (
							<ProviderCard key={ p.key } provider={ p } active={ provider === p.key } disabled={ locked.provider } onSelect={ setProvider } />
						) ) }
					</div>
				</SettingRow>
			</SettingsGroup>

			<SetupGuide
				provider={ provider }
				providerLabel={ meta.providers.find( ( p ) => p.key === provider )?.label || provider }
				settings={ s }
				credentials={ c }
			/>

			<SettingsGroup
				id="access-key"
				title={ provider === 'r2' ? __( 'Account ID and access key', 'gemoffload' ) : __( 'Access key', 'gemoffload' ) }
				description={ keyText }
			>
				<SettingRow
					label={ __( 'Where to keep these details', 'gemoffload' ) }
					description={ __( 'In the database you fill them in here. In wp-config.php you add them yourself, which keeps the secret out of the database and out of any database backup.', 'gemoffload' ) }
				>
					<div className="gemoffload-segmented" role="group" aria-label={ __( 'Where to keep these details', 'gemoffload' ) }>
						{ [
							[ 'database', __( 'Database', 'gemoffload' ) ],
							[ 'config', 'wp-config.php' ],
						].map( ( [ value, label ] ) => (
							<button key={ value } type="button" aria-pressed={ keep === value } className={ keep === value ? 'is-active' : '' } onClick={ () => chooseKeep( value ) }>
								{ label }
							</button>
						) ) }
					</div>
				</SettingRow>

				{ keep === 'database' && (
					<>
						{ provider === 'r2' && (
							<SettingRow input required label={ __( 'Account ID', 'gemoffload' ) } htmlFor="gemoffload-f-account-id" description={ __( 'Cloudflare dashboard → R2 → Account details.', 'gemoffload' ) }>
								<input id="gemoffload-f-account-id" className="gemoffload-input" value={ s.endpoint.account_id } onChange={ ( e ) => setSetting( [ 'endpoint', 'account_id' ], e.target.value.trim() ) } placeholder="9f2c4e1a…" />
							</SettingRow>
						) }
						<SettingRow input required label={ __( 'Access key ID', 'gemoffload' ) } htmlFor="gemoffload-f-access-key">
							<input id="gemoffload-f-access-key" className="gemoffload-input" autoComplete="off" value={ c.access_key_id } onChange={ ( e ) => setCredential( 'access_key_id', e.target.value.trim() ) } />
						</SettingRow>
						<SettingRow
							input
							required
							label={ __( 'Secret access key', 'gemoffload' ) }
							htmlFor="gemoffload-f-secret-key"
							description={ __( 'Encrypted with libsodium before it is stored, and never sent back to the browser.', 'gemoffload' ) }
						>
							<div className="relative">
								<input
									id="gemoffload-f-secret-key"
									className="gemoffload-input !pr-10"
									type={ showSecret ? 'text' : 'password' }
									autoComplete="new-password"
									value={ c.secret_access_key }
									onFocus={ ( e ) => c.secret_access_key.startsWith( '••••' ) && e.target.select() }
									onChange={ ( e ) => setCredential( 'secret_access_key', e.target.value ) }
								/>
								<button type="button" className="absolute right-2 top-1/2 flex -translate-y-1/2 p-1 text-[var(--gemoffload-text-muted)]" onClick={ () => setShowSecret( ( v ) => ! v ) } aria-label={ __( 'Show or hide the secret', 'gemoffload' ) }>
									{ showSecret ? <EyeOff size={ 16 } /> : <Eye size={ 16 } /> }
								</button>
							</div>
						</SettingRow>
					</>
				) }

				{ keep === 'config' && (
					<SettingRow
						stacked
						label={ __( 'Add these lines to wp-config.php yourself', 'gemoffload' ) }
						description={ __( 'Open wp-config.php and paste them above the line /* That\'s all, stop editing! */. Replace each placeholder with your own value. GemOffload then reads the details from there and shows these fields locked.', 'gemoffload' ) }
					>
						<div className="flex w-full flex-col gap-3">
							{ missing.length === 0 ? (
								<GOSAlert type="success">{ __( 'wp-config.php already has everything this connection needs.', 'gemoffload' ) }</GOSAlert>
							) : (
								<GOSAlert type="warning">
									{ sprintf(
										/* translators: %s: constant names */
										__( 'Not in wp-config.php yet: %s. Add them, then save. Saving is refused until they are there; choose Database to type them here instead.', 'gemoffload' ),
										missing.join( ', ' )
									) }
								</GOSAlert>
							) }
							<CodeBlock title="wp-config.php" code={ configSnippet } />
						</div>
					</SettingRow>
				) }
			</SettingsGroup>

			<SettingsGroup id="endpoint" title={ __( 'Endpoint', 'gemoffload' ) } description={ endpointText }>
				{ provider === 'r2' && (
					<SettingRow input label={ __( 'Jurisdiction', 'gemoffload' ) } htmlFor="gemoffload-f-jurisdiction" description={ __( 'Only for buckets created with a data-location jurisdiction.', 'gemoffload' ) }>
						<GOSSelect
							value={ s.endpoint.jurisdiction }
							inputId="gemoffload-f-jurisdiction"
							onChange={ ( v ) => setSetting( [ 'endpoint', 'jurisdiction' ], v ) }
							options={ [
								{ value: '', label: __( 'Default', 'gemoffload' ) },
								{ value: 'eu', label: __( 'European Union (EU)', 'gemoffload' ) },
								{ value: 'fedramp', label: 'FedRAMP' },
							] }
							aria-label={ __( 'Jurisdiction', 'gemoffload' ) }
						/>
					</SettingRow>
				) }
				{ provider === 'aws' && (
					<SettingRow input required label={ __( 'Region', 'gemoffload' ) } htmlFor="gemoffload-f-region">
						<GOSSelect
							value={ s.endpoint.region }
							inputId="gemoffload-f-region"
							onChange={ ( v ) => setSetting( [ 'endpoint', 'region' ], v ) }
							options={ AWS_REGIONS.map( ( r ) => ( { value: r, label: r } ) ) }
							isSearchable
							aria-label={ __( 'Region', 'gemoffload' ) }
						/>
					</SettingRow>
				) }
				{ provider === 'custom' && (
					<>
						<SettingRow input required label={ __( 'Endpoint URL', 'gemoffload' ) } htmlFor="gemoffload-f-endpoint" description={ __( 'For example https://s3.eu-central-1.wasabisys.com', 'gemoffload' ) }>
							<input id="gemoffload-f-endpoint" className="gemoffload-input" value={ s.endpoint.url } onChange={ ( e ) => setSetting( [ 'endpoint', 'url' ], e.target.value.trim() ) } placeholder="https://" />
						</SettingRow>
						<SettingRow input label={ __( 'Region', 'gemoffload' ) } htmlFor="gemoffload-f-region">
							<input id="gemoffload-f-region" className="gemoffload-input" value={ s.endpoint.region } onChange={ ( e ) => setSetting( [ 'endpoint', 'region' ], e.target.value.trim() ) } placeholder="us-east-1" />
						</SettingRow>
						<SettingRow label={ __( 'Path-style addressing', 'gemoffload' ) } description={ __( 'endpoint/bucket/key instead of bucket.endpoint/key. MinIO needs it.', 'gemoffload' ) }>
							<GOSToggle checked={ !! s.endpoint.path_style } onChange={ ( v ) => setSetting( [ 'endpoint', 'path_style' ], v ) } label={ __( 'Path-style addressing', 'gemoffload' ) } />
						</SettingRow>
					</>
				) }
			</SettingsGroup>

			<SettingsGroup
				id="secrets"
				title={ __( 'How secrets are kept', 'gemoffload' ) }
				description={ __( 'Add these lines to wp-config.php, above the line /* That\'s all, stop editing! */.', 'gemoffload' ) }
			>
				<SettingRow stacked>
					<div className="flex w-full flex-col gap-3">
						{ meta.constants?.encryption_key ? (
							<GOSAlert type="success">{ __( 'The secret key is encrypted with GEMOFFLOAD_KEY from wp-config.php.', 'gemoffload' ) }</GOSAlert>
						) : (
							<>
								<GOSAlert type="info">
									{ __( 'The secret key is encrypted with a key made from your WordPress salts, so changing the salts makes it unreadable. Your own key in wp-config.php avoids that. One was generated for you below, in this browser; it is never sent anywhere.', 'gemoffload' ) }
								</GOSAlert>
								<CodeBlock
									title="wp-config.php"
									code={ keySnippet }
									actions={
										<button type="button" className="gemoffload-btn gemoffload-btn--outline gemoffload-btn--sm" onClick={ () => setEncKey( randomKey() ) }>
											<RefreshCw size={ 13 } />
											{ __( 'New key', 'gemoffload' ) }
										</button>
									}
								/>
								<GOSAlert type="warning">
									{ __( 'After adding the key, enter each provider\'s secret access key again in Access key above and save: secrets stored before were encrypted with the old key.', 'gemoffload' ) }
								</GOSAlert>
							</>
						) }
					</div>
				</SettingRow>
			</SettingsGroup>

			<SettingsGroup
				id="buckets"
				title={ __( 'Buckets', 'gemoffload' ) }
				description={ __( 'Public media goes to the public bucket behind your CDN domain. Protected files go to the private bucket and are only ever served through short-lived signed URLs.', 'gemoffload' ) }
			>
				<SettingRow input required label={ __( 'Public bucket', 'gemoffload' ) } htmlFor="gemoffload-f-public-bucket">
					<input id="gemoffload-f-public-bucket" className="gemoffload-input" value={ s.buckets.public.name } onChange={ ( e ) => setSetting( [ 'buckets', 'public', 'name' ], e.target.value.trim().toLowerCase() ) } placeholder="my-site-media" />
				</SettingRow>
				<SettingRow
					input
					required={ provider === 'r2' }
					label={ __( 'Public URL', 'gemoffload' ) }
					htmlFor="gemoffload-f-public-url"
					description={
						provider === 'r2'
							? __( 'Your R2 custom domain (recommended) or the r2.dev subdomain, which is rate-limited and meant for testing.', 'gemoffload' )
							: __( 'Your CloudFront or CDN domain. Leave empty to use the bucket’s own address (needs a public-read bucket policy).', 'gemoffload' )
					}
				>
					<input id="gemoffload-f-public-url" className="gemoffload-input" value={ s.buckets.public.public_url } onChange={ ( e ) => setSetting( [ 'buckets', 'public', 'public_url' ], e.target.value.trim() ) } placeholder="https://media.example.com" />
				</SettingRow>
				<SettingRow
					input
					label={ __( 'Private bucket', 'gemoffload' ) }
					htmlFor="gemoffload-f-private-bucket"
					description={ __( 'Keep "Block public access" on. Without it, no file can be made private.', 'gemoffload' ) }
				>
					<input id="gemoffload-f-private-bucket" className="gemoffload-input" value={ s.buckets.private.name } onChange={ ( e ) => setSetting( [ 'buckets', 'private', 'name' ], e.target.value.trim().toLowerCase() ) } placeholder="my-site-protected" />
				</SettingRow>
			</SettingsGroup>

			<SettingsGroup
				id="test"
				title={ __( 'Test connection', 'gemoffload' ) }
				description={
					isDirty
						? __( 'Testing doesn\'t save. Save to keep these values.', 'gemoffload' )
						: __( 'Tests the values above, saved or not: uploads, reads and deletes a small probe file.', 'gemoffload' )
				}
			>
				<SettingRow stacked>
					<div>
						<button type="button" className="gemoffload-btn gemoffload-btn--soft" onClick={ test } disabled={ testing }>
							{ testing ? <Loader2 size={ 16 } className="gemoffload-spin" /> : <PlugZap size={ 16 } /> }
							{ testing ? __( 'Testing…', 'gemoffload' ) : __( 'Test connection', 'gemoffload' ) }
						</button>
					</div>
					{ results && results.results?.length > 0 && (
						<div className="flex w-full flex-col gap-4">
							{ results.ok && (
								<GOSAlert type="success">
									{ sprintf(
										/* translators: %d: number of buckets */
										__( 'Connection works for %d bucket(s). Save to apply.', 'gemoffload' ),
										results.results.length
									) }
								</GOSAlert>
							) }
							<div className="grid grid-cols-1 gap-3 md:grid-cols-2">
								{ results.results.map( ( r ) => (
									<TestResult key={ r.role } result={ r } />
								) ) }
							</div>
						</div>
					) }
				</SettingRow>
			</SettingsGroup>
		</>
	);
};

export default ConnectionTab;
