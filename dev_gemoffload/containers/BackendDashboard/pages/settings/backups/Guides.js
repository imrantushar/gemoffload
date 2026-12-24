import React, { useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { BookOpen, ChevronDown } from 'lucide-react';
import GOSAlert from '@GOSComponents/GOSAlert';
import { Step } from '../SetupGuide';

const link = ( label, url ) => ( { label, url } );

const bucketPolicy = ( bucket ) => JSON.stringify( {
	Version: '2012-10-17',
	Statement: [
		{ Effect: 'Allow', Action: [ 's3:ListBucket' ], Resource: [ `arn:aws:s3:::${ bucket }` ] },
		{ Effect: 'Allow', Action: [ 's3:GetObject', 's3:PutObject', 's3:DeleteObject', 's3:AbortMultipartUpload', 's3:ListMultipartUploadParts' ], Resource: [ `arn:aws:s3:::${ bucket }/*` ] },
	],
}, null, 2 );

// ── S3-compatible services ───────────────────────────────────────────────

const s3Steps = ( { settings, f, keys } ) => {
	const bucket = settings.bucket || 'mysite-backups';
	const folder = {
		title: __( 'Choose a folder', 'gemoffload' ),
		body: [ __( 'Backups go into this folder inside the bucket. Keep "backups", or use one folder per site if several sites share the bucket.', 'gemoffload' ) ],
		fills: [ f( 'folder', __( 'Folder', 'gemoffload' ), true ) ],
	};
	const bucketStep = ( title, body, links ) => ( { title, body, links, fills: [ f( 'bucket', __( 'Private bucket', 'gemoffload' ) ) ] } );
	const keyStep = ( title, body, extra = {} ) => ( { title, body, fills: keys(), ...extra } );
	const newBucket = __( 'Create a new bucket for backups', 'gemoffload' );

	const services = {
		aws: [
			{
				title: __( 'Create a private bucket in S3', 'gemoffload' ),
				body: [
					__( 'In the AWS console open S3 and select Create bucket. Pick a region, give the bucket a name such as mysite-backups, and keep Block all public access switched on.', 'gemoffload' ),
					__( 'Enter the region code (such as us-east-1) under Region and the name under Private bucket. Leave Endpoint address empty.', 'gemoffload' ),
				],
				links: [ link( __( 'Open S3', 'gemoffload' ), 'https://s3.console.aws.amazon.com/s3/home' ) ],
				fills: [ f( 'region', __( 'Region', 'gemoffload' ) ), f( 'bucket', __( 'Private bucket', 'gemoffload' ) ) ],
			},
			{
				title: __( 'Create a user that can only reach this bucket', 'gemoffload' ),
				body: [
					__( 'Open IAM → Users → Create user, without console access. Choose Attach policies directly → Create policy → JSON, paste the policy below, save it, and attach it to the user.', 'gemoffload' ),
					__( 'Fill in Private bucket first so the policy carries its name.', 'gemoffload' ),
				],
				links: [ link( __( 'Open IAM users', 'gemoffload' ), 'https://console.aws.amazon.com/iam/home#/users' ) ],
				copy: { label: __( 'Permissions policy', 'gemoffload' ), text: bucketPolicy( bucket ) },
			},
			keyStep( __( 'Create an access key', 'gemoffload' ), [ __( 'Open the user → Security credentials → Create access key → Application running outside AWS. Copy both values now: the secret is shown only once.', 'gemoffload' ) ] ),
		],
		r2: [
			bucketStep( newBucket, [ __( 'In Cloudflare open R2 → Create bucket. Leave public access off: no custom domain and no R2.dev address.', 'gemoffload' ) ], [ link( __( 'Open R2', 'gemoffload' ), 'https://dash.cloudflare.com/?to=/:account/r2/overview' ) ] ),
			{
				title: __( 'Enter the endpoint address', 'gemoffload' ),
				body: [
					__( 'Copy your Account ID from the R2 overview page and enter https://ACCOUNT_ID.r2.cloudflarestorage.com. For an EU bucket use https://ACCOUNT_ID.eu.r2.cloudflarestorage.com.', 'gemoffload' ),
					__( 'Leave Region empty.', 'gemoffload' ),
				],
				fills: [ f( 'endpoint', __( 'Endpoint address', 'gemoffload' ) ) ],
			},
			keyStep( __( 'Create an API token', 'gemoffload' ), [ __( 'Under Manage API tokens create a token with Object Read & Write, limited to this bucket. Copy the Access Key ID and the Secret Access Key now: the secret is shown only once.', 'gemoffload' ) ], { links: [ link( __( 'Open API tokens', 'gemoffload' ), 'https://dash.cloudflare.com/?to=/:account/r2/api-tokens' ) ] } ),
		],
		b2: [
			bucketStep( newBucket, [ __( 'In Backblaze open B2 Cloud Storage → Buckets → Create a Bucket and set Files in Bucket are to Private.', 'gemoffload' ) ], [ link( __( 'Open B2 buckets', 'gemoffload' ), 'https://secure.backblaze.com/b2_buckets.htm' ) ] ),
			{
				title: __( 'Copy the region', 'gemoffload' ),
				body: [ __( 'The bucket shows an Endpoint such as s3.us-west-004.backblazeb2.com. Enter only the middle part (us-west-004) under Region and leave Endpoint address empty.', 'gemoffload' ) ],
				fills: [ f( 'region', __( 'Region', 'gemoffload' ) ) ],
			},
			keyStep( __( 'Create an application key', 'gemoffload' ), [
				__( 'Open Application Keys → Add a New Application Key. Limit it to this bucket, choose Read and Write, and tick Allow List All Bucket Names. The master key does not work here.', 'gemoffload' ),
				__( 'keyID is the Access key ID. applicationKey is the Secret access key and is shown only once.', 'gemoffload' ),
			] ),
		],
		wasabi: [
			{
				title: __( 'Create a private bucket', 'gemoffload' ),
				body: [ __( 'In the Wasabi console create a bucket and keep it private. Enter its region code (such as eu-central-1) under Region and leave Endpoint address empty.', 'gemoffload' ) ],
				links: [ link( __( 'Open Wasabi', 'gemoffload' ), 'https://console.wasabisys.com/' ) ],
				fills: [ f( 'region', __( 'Region', 'gemoffload' ) ), f( 'bucket', __( 'Private bucket', 'gemoffload' ) ) ],
			},
			keyStep( __( 'Create an access key', 'gemoffload' ), [ __( 'Best practice: create a sub-user, attach the policy below to it, and create the access key for that user. Copy both values now: they are shown only once.', 'gemoffload' ) ], { copy: { label: __( 'Permissions policy', 'gemoffload' ), text: bucketPolicy( bucket ) } } ),
		],
		spaces: [
			{
				title: __( 'Create a Space', 'gemoffload' ),
				body: [ __( 'In DigitalOcean open Spaces Object Storage → create a bucket and keep file listing restricted. Enter the datacenter code (such as nyc3) under Region and the Space name under Private bucket. Leave Endpoint address empty.', 'gemoffload' ) ],
				links: [ link( __( 'Open Spaces', 'gemoffload' ), 'https://cloud.digitalocean.com/spaces' ) ],
				fills: [ f( 'region', __( 'Region', 'gemoffload' ) ), f( 'bucket', __( 'Private bucket', 'gemoffload' ) ) ],
			},
			keyStep( __( 'Create an access key', 'gemoffload' ), [ __( 'Open the Spaces access keys page → Create Access Key. Choose Limited access, pick this Space and allow Read, Write and Delete. Copy both values now: the secret is shown only once.', 'gemoffload' ) ] ),
		],
		gcs: [
			bucketStep( newBucket, [ __( 'In Google Cloud open Cloud Storage → Buckets → Create. Keep public access prevention enforced.', 'gemoffload' ), __( 'Leave Region and Endpoint address empty.', 'gemoffload' ) ], [ link( __( 'Open Cloud Storage', 'gemoffload' ), 'https://console.cloud.google.com/storage/browser' ) ] ),
			{
				title: __( 'Create a service account for the bucket', 'gemoffload' ),
				body: [ __( 'In IAM & Admin → Service Accounts create an account. Then open the bucket → Permissions → Grant access, and give that account the Storage Object Admin role.', 'gemoffload' ) ],
				links: [ link( __( 'Open service accounts', 'gemoffload' ), 'https://console.cloud.google.com/iam-admin/serviceaccounts' ) ],
			},
			keyStep( __( 'Create an HMAC key', 'gemoffload' ), [ __( 'Open Cloud Storage → Settings → Interoperability → Create a key for a service account. Copy the access key and secret now: the secret is shown only once. A new key can take a minute to start working.', 'gemoffload' ) ], { links: [ link( __( 'Open storage settings', 'gemoffload' ), 'https://console.cloud.google.com/storage/settings' ) ] } ),
		],
		custom: [
			bucketStep( newBucket, [ __( 'Create a bucket in your service and keep it private. Never reuse a bucket whose files the public can read.', 'gemoffload' ) ] ),
			{
				title: __( 'Enter the endpoint and region', 'gemoffload' ),
				body: [ __( 'Enter the service\'s S3 address, starting with https://, and its region. If unsure about the region, leave it empty to use us-east-1. For MinIO, switch on Path-style addresses.', 'gemoffload' ) ],
				fills: [ f( 'endpoint', __( 'Endpoint address', 'gemoffload' ) ), f( 'region', __( 'Region', 'gemoffload' ), true ) ],
			},
			keyStep( __( 'Create an access key', 'gemoffload' ), [ __( 'Create a key that can list, read, write and delete objects in this bucket. Copy both parts.', 'gemoffload' ) ] ),
		],
	};

	return [
		{
			title: __( 'Choose your service', 'gemoffload' ),
			body: [ __( 'Pick it in the Service list below. These steps change to match your choice.', 'gemoffload' ) ],
		},
		...( services[ settings.provider || 'aws' ] || services.custom ),
		folder,
	];
};

// ── Cloud drives (your own app, then Connect) ────────────────────────────

const redirectStep = ( redirectUri ) => ( { label: __( 'Redirect address', 'gemoffload' ), text: redirectUri } );

const appKeys = ( f, title, body ) => ( {
	title,
	body,
	fills: [ f( 'client_id', __( 'App client ID', 'gemoffload' ) ), f( 'client_secret', __( 'App client secret', 'gemoffload' ) ) ],
} );

const folderStep = ( f, body ) => ( {
	title: __( 'Name the backup folder', 'gemoffload' ),
	body: [ body ],
	fills: [ f( 'folder', __( 'Folder', 'gemoffload' ), true ) ],
} );

const driveSteps = ( { f, redirectUri } ) => [
	{
		title: __( 'Create a Google Cloud project', 'gemoffload' ),
		body: [ __( 'Sign in to Google Cloud and create a project, or pick one you already have. Keep it selected for the next steps.', 'gemoffload' ) ],
		links: [ link( __( 'New project', 'gemoffload' ), 'https://console.cloud.google.com/projectcreate' ) ],
	},
	{
		title: __( 'Switch on the Google Drive API', 'gemoffload' ),
		body: [ __( 'Open Google Drive API and select Enable.', 'gemoffload' ) ],
		links: [ link( __( 'Open Drive API', 'gemoffload' ), 'https://console.cloud.google.com/apis/library/drive.googleapis.com' ) ],
	},
	{
		title: __( 'Set up the consent screen and publish it', 'gemoffload' ),
		body: [
			__( 'Open Google Auth Platform. Under Branding enter an app name and your email address. Under Audience choose External.', 'gemoffload' ),
			__( 'Then select Publish app under Audience. While the app stays in Testing, only test users can connect and the connection stops working after 7 days.', 'gemoffload' ),
		],
		links: [ link( __( 'Open Google Auth Platform', 'gemoffload' ), 'https://console.cloud.google.com/auth/overview' ) ],
	},
	{
		title: __( 'Create the OAuth client', 'gemoffload' ),
		body: [ __( 'Open Clients → Create client → Web application. Under Authorized redirect URIs add the address below exactly as shown, then create.', 'gemoffload' ) ],
		links: [ link( __( 'Open Clients', 'gemoffload' ), 'https://console.cloud.google.com/auth/clients' ) ],
		copy: redirectStep( redirectUri ),
	},
	appKeys( f, __( 'Copy the client ID and secret', 'gemoffload' ), [ __( 'Paste the Client ID into App client ID and the Client secret into App client secret. Copy the secret as soon as it appears: Google may not show it again.', 'gemoffload' ) ] ),
	folderStep( f, __( 'The plugin creates this folder in your My Drive. It can only see files it created itself.', 'gemoffload' ) ),
];

const dropboxSteps = ( { f, redirectUri } ) => [
	{
		title: __( 'Create a Dropbox app', 'gemoffload' ),
		body: [ __( 'In the Dropbox App Console select Create app. Choose Scoped access, then App folder, and give it a name.', 'gemoffload' ) ],
		links: [ link( __( 'Open App Console', 'gemoffload' ), 'https://www.dropbox.com/developers/apps' ) ],
	},
	{
		title: __( 'Allow reading and writing files', 'gemoffload' ),
		body: [ __( 'On the Permissions tab tick files.metadata.read, files.content.write and files.content.read, then select Submit. Do this before you connect.', 'gemoffload' ) ],
	},
	{
		title: __( 'Add the redirect address', 'gemoffload' ),
		body: [ __( 'On the Settings tab, under OAuth 2, paste this into Redirect URIs and select Add.', 'gemoffload' ) ],
		copy: redirectStep( redirectUri ),
	},
	appKeys( f, __( 'Copy the app key and secret', 'gemoffload' ), [ __( 'On the Settings tab, paste App key into App client ID. Select Show beside App secret and paste it into App client secret.', 'gemoffload' ) ] ),
	folderStep( f, __( 'The folder is created inside Apps → your app name in your Dropbox.', 'gemoffload' ) ),
];

const oneDriveSteps = ( { f, redirectUri } ) => [
	{
		title: __( 'Register an app with Microsoft', 'gemoffload' ),
		body: [
			__( 'Open App registrations → New registration and give it a name. Microsoft requires a directory for this; creating a free Azure account gives you one.', 'gemoffload' ),
			__( 'Supported account types: choose the option that includes any organizational directory and personal Microsoft accounts. A single-tenant app will not work.', 'gemoffload' ),
		],
		links: [ link( __( 'Open App registrations', 'gemoffload' ), 'https://entra.microsoft.com/#view/Microsoft_AAD_RegisteredApps/ApplicationsListBlade' ) ],
	},
	{
		title: __( 'Add the redirect address', 'gemoffload' ),
		body: [ __( 'On the same form (or later under Authentication), choose the platform Web, paste this address and register.', 'gemoffload' ) ],
		copy: redirectStep( redirectUri ),
	},
	{
		title: __( 'Add the permissions', 'gemoffload' ),
		body: [ __( 'Open API permissions → Add a permission → Microsoft Graph → Delegated permissions. Add Files.ReadWrite.AppFolder and offline_access.', 'gemoffload' ) ],
	},
	appKeys( f, __( 'Copy the client ID and create a secret', 'gemoffload' ), [
		__( 'From Overview, paste Application (client) ID into App client ID.', 'gemoffload' ),
		__( 'Open Certificates & secrets → New client secret. Paste the Value (not the Secret ID) into App client secret. Note the expiry date: backups stop uploading when the secret expires.', 'gemoffload' ),
	] ),
	folderStep( f, __( 'The folder is created inside the app\'s own folder under Apps in your OneDrive. Personal Microsoft accounts support this; a work or school account may refuse it.', 'gemoffload' ) ),
];

// ── Servers ──────────────────────────────────────────────────────────────

const serverSteps = ( { settings, f } ) => {
	const protocol = settings.protocol || 'sftp';
	const sftp = 'sftp' === protocol;
	const host = /^[A-Za-z0-9.-]+$/.test( settings.host || '' ) ? settings.host : 'example.com';
	const port = /^\d+$/.test( settings.port || '' ) ? settings.port : '22';
	const steps = [
		{
			title: __( 'Choose the protocol', 'gemoffload' ),
			body: [ __( 'Use SFTP when your server offers it, otherwise FTPS. Plain FTP sends your password and backups unencrypted. These steps change to match your choice.', 'gemoffload' ) ],
		},
		{
			title: __( 'Enter the server and login', 'gemoffload' ),
			body: [
				__( 'Get the host name, username and password from your hosting provider. Enter the host name only, such as backup.example.com, without ftp:// or a path.', 'gemoffload' ),
				sftp ? __( 'Leave Port empty for 22.', 'gemoffload' ) : __( 'Leave Port empty for 21.', 'gemoffload' ),
			],
			fills: [ f( 'host', __( 'Host', 'gemoffload' ) ), f( 'port', __( 'Port', 'gemoffload' ), true ), f( 'username', __( 'Username', 'gemoffload' ) ), f( 'password', __( 'Password or key passphrase', 'gemoffload' ), true ) ],
		},
	];
	if ( sftp ) {
		steps.push(
			{
				title: __( 'Use a key instead of a password', 'gemoffload' ),
				optional: true,
				body: [ __( 'Put the private key and its .pub file on this web server, outside the public website folder. Enter the private key\'s full path, and its passphrase (if it has one) under Password or key passphrase.', 'gemoffload' ) ],
				fills: [ f( 'key_file', __( 'SSH private key file', 'gemoffload' ), true ) ],
			},
			{
				title: __( 'Add the server\'s fingerprint', 'gemoffload' ),
				body: [
					__( 'Run this in a terminal and copy a value that starts with SHA256: into SFTP host fingerprint. Check it matches what your host publishes.', 'gemoffload' ),
					__( 'The command prints one line per key type. If Test fails, try the value from another line. If the plugin asks for MD5, add -E md5 after ssh-keygen.', 'gemoffload' ),
				],
				copy: { label: __( 'Show the fingerprint', 'gemoffload' ), text: `ssh-keyscan -p ${ port } ${ host } | ssh-keygen -lf -` },
				fills: [ f( 'fingerprint', __( 'SFTP host fingerprint', 'gemoffload' ) ) ],
			}
		);
	} else if ( 'ftps' === protocol ) {
		steps.push( {
			title: __( 'Check the certificate', 'gemoffload' ),
			body: [ __( 'The server needs explicit FTPS (AUTH TLS) and a valid certificate for the host name you entered. A self-signed certificate is refused.', 'gemoffload' ) ],
		} );
	} else {
		steps.push( {
			title: __( 'Accept the risk of plain FTP', 'gemoffload' ),
			body: [ __( 'Switch on "Allow without verification". Also switch on encryption under Schedule and security, so the backup files cannot be read on the way.', 'gemoffload' ) ],
		} );
	}
	steps.push( {
		title: __( 'Choose the folder', 'gemoffload' ),
		body: [ __( 'A name such as backups is relative to the login folder. Keep it outside any public website folder.', 'gemoffload' ) ],
		fills: [ f( 'folder', __( 'Folder', 'gemoffload' ), true ) ],
	} );
	return steps;
};

const webDavSteps = ( { f } ) => [
	{
		title: __( 'Create a backup folder', 'gemoffload' ),
		body: [ __( 'Sign in to Nextcloud, ownCloud or your WebDAV service and create a folder such as backups.', 'gemoffload' ) ],
	},
	{
		title: __( 'Copy the folder address', 'gemoffload' ),
		body: [ __( 'For Nextcloud it is https://cloud.example.com/remote.php/dav/files/USER/backups, with your own domain and username. The Files settings panel in Nextcloud shows your WebDAV address; add the folder name to it.', 'gemoffload' ) ],
		fills: [ f( 'url', __( 'Folder address', 'gemoffload' ) ) ],
	},
	{
		title: __( 'Create an app password', 'gemoffload' ),
		body: [
			__( 'In Nextcloud open your account settings → Security → Devices & sessions, name the app and create the password. Copy it now: it is shown only once.', 'gemoffload' ),
			__( 'It also works with two-factor sign-in, and you can revoke it without changing your main password.', 'gemoffload' ),
		],
		fills: [ f( 'username', __( 'Username', 'gemoffload' ) ), f( 'password', __( 'Password or app password', 'gemoffload' ) ) ],
	},
	{
		title: __( 'Large sites: use smaller archives', 'gemoffload' ),
		optional: true,
		body: [ __( 'Each file is uploaded in one request. If uploads fail on big files, lower "Split archives at (MB)" under Schedule and security.', 'gemoffload' ) ],
	},
];

const localSteps = ( { f } ) => [
	{
		title: __( 'Choose where to keep the files', 'gemoffload' ),
		body: [
			__( 'Leave Folder empty to use a protected folder in wp-content. This is enough to start.', 'gemoffload' ),
			__( 'To use another place, enter a full path that PHP can write to, outside the public website, such as /home/account/site-backups. Ask your host if unsure.', 'gemoffload' ),
		],
		fills: [ f( 'path', __( 'Folder', 'gemoffload' ), true ) ],
	},
	{
		title: __( 'Add a second destination elsewhere', 'gemoffload' ),
		optional: true,
		body: [ __( 'A copy on this server is lost if the server is. Add a cloud service or another server as well.', 'gemoffload' ) ],
	},
];

const bucketSteps = ( { f } ) => [
	{
		title: __( 'Connect your storage', 'gemoffload' ),
		body: [ __( 'Open the Connection tab, enter your provider and keys, switch Cloud storage on and save. The guide on that tab walks through each field.', 'gemoffload' ) ],
	},
	{
		title: __( 'Add a private bucket', 'gemoffload' ),
		body: [ __( 'On the Connection tab fill in Private bucket. It must be different from the public bucket and must not be publicly readable.', 'gemoffload' ) ],
	},
	folderStep( f, __( 'Backups go into this folder inside the private bucket.', 'gemoffload' ) ),
];

const GUIDES = {
	local: localSteps,
	bucket: bucketSteps,
	s3: s3Steps,
	gdrive: driveSteps,
	dropbox: dropboxSteps,
	onedrive: oneDriveSteps,
	server: serverSteps,
	webdav: webDavSteps,
};

/** DOM id of a destination's field, so a guide step can jump to it. */
export const fieldId = ( index, key ) => `gemoffload-bk-${ index }-${ key }`;

const finishText = ( oauth ) => ( oauth
	? __( 'Select Save destinations, then Connect, sign in and allow access. When the card shows Connected, select Test.', 'gemoffload' )
	: __( 'Select Save destinations, then Test. It writes, reads and deletes a small file.', 'gemoffload' ) );

/**
 * Step-by-step setup for one destination card. Open while the destination is
 * new or not yet connected.
 */
const DestinationGuide = ( { row, index, type, redirectUri } ) => {
	const [ open, setOpen ] = useState( ! row.id || ( type.oauth && ! row.connected ) );
	const build = GUIDES[ row.type ];
	if ( ! build ) {
		return null; // Destinations added by other plugins bring no guide.
	}
	const f = ( key, label, optional = false ) => ( { id: fieldId( index, key ), label, value: row.settings[ key ], optional } );
	const keys = () => [ f( 'access_key', __( 'Access key ID', 'gemoffload' ) ), f( 'secret_key', __( 'Secret access key', 'gemoffload' ) ) ];
	const steps = [
		...build( { settings: row.settings, f, keys, redirectUri } ),
		{
			title: type.oauth ? __( 'Save, connect and test', 'gemoffload' ) : __( 'Save and test', 'gemoffload' ),
			body: [
				finishText( type.oauth ),
				__( 'Before your first backup, switch on encryption under Schedule and security.', 'gemoffload' ),
			],
		},
	];

	return (
		<div className="rounded-[8px] border border-[var(--gemoffload-border-color)] bg-[var(--gemoffload-secondary-color)]">
			<button type="button" className="flex w-full items-center justify-between gap-4 border-0 bg-transparent px-4 py-3 text-left" onClick={ () => setOpen( ( v ) => ! v ) } aria-expanded={ open }>
				<span className="flex items-center gap-3">
					<span className="flex h-8 w-8 shrink-0 items-center justify-center rounded-[6px] bg-[var(--gemoffload-second-primary)] text-[var(--gemoffload-primary)]">
						<BookOpen size={ 16 } />
					</span>
					<span>
						{ /* translators: %s: destination type */ }
						<span className="block text-[14px] font-semibold">{ sprintf( __( 'How to set up %s', 'gemoffload' ), type.label ) }</span>
						{ /* translators: %d: number of steps */ }
						<span className="block text-[12px] text-[var(--gemoffload-font-secondary-color)]">{ sprintf( __( '%d steps', 'gemoffload' ), steps.length ) }</span>
					</span>
				</span>
				<ChevronDown size={ 18 } className="shrink-0 text-[var(--gemoffload-text-muted)] transition-transform" style={ { transform: open ? 'rotate(180deg)' : 'none' } } />
			</button>
			{ open && (
				<div className="border-t border-[var(--gemoffload-border-color)] bg-[var(--gemoffload-background)] px-4 py-5">
					{ type.oauth && /^http:\/\/(?!localhost|127\.0\.0\.1)/.test( redirectUri ) && (
						<div className="mb-4"><GOSAlert type="warning">{ __( 'This site\'s address does not use https. Cloud services refuse such a redirect address, so set up HTTPS first.', 'gemoffload' ) }</GOSAlert></div>
					) }
					{ 'onedrive' === row.type && redirectUri.includes( '?' ) && (
						<div className="mb-4"><GOSAlert type="warning">{ __( 'Microsoft can refuse a redirect address that contains "?". Choose any permalink structure except Plain under Settings → Permalinks, then reload this page.', 'gemoffload' ) }</GOSAlert></div>
					) }
					<ol className="m-0 flex list-none flex-col gap-5 p-0">
						{ steps.map( ( step, i ) => (
							<Step key={ step.title } step={ step } index={ i } />
						) ) }
					</ol>
				</div>
			) }
		</div>
	);
};

export default DestinationGuide;
