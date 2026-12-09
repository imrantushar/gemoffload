import React, { useEffect, useRef, useState } from 'react';
import { useDispatch, useSelector } from 'react-redux';
import { __ } from '@wordpress/i18n';
import { Cloud, Image, ShieldCheck, Layers, Palette, DatabaseBackup } from 'lucide-react';
import PageLayout from '@GOSComponents/PageLayout';
import NavigationBlocker from '@GOSComponents/NavigationBlocker';
import BackupConfirm from '@GOSComponents/BackupConfirm';
import { getSettings, saveSettings } from '@GOSRedux/Slices/settingSlice/settingSlice';
import { getStatus } from '@GOSRedux/Slices/statusSlice/statusSlice';
import { useQuery } from '@GOSUtils/helper';
import { useThemeMode } from '@GOSUtils/theme';
import ConnectionTab from './ConnectionTab';
import MediaTab from './MediaTab';
import SecurityTab from './SecurityTab';
import ProductsTab from './ProductsTab';
import BackupsTab from './backups';
import SettingsSidebar from './SettingsSidebar';
import { ChoiceCard, SettingRow, SettingsGroup, SettingsPanel, slug } from './common';

const TABS = [
	{ key: 'connection', label: __( 'Connection', 'gemoffload' ), icon: Cloud, description: __( 'Where your files are stored, and the keys that let this site use it.', 'gemoffload' ) },
	{ key: 'media', label: __( 'Media library', 'gemoffload' ), icon: Image, description: __( 'How the media library uses the cloud.', 'gemoffload' ) },
	{ key: 'contexts', label: __( 'Plugins', 'gemoffload' ), icon: Layers, description: __( 'GemOffload finds the active plugins it supports and lists what each one stores. Switching something off keeps new files where they are. Files already private stay private.', 'gemoffload' ) },
	{ key: 'security', label: __( 'Security', 'gemoffload' ), icon: ShieldCheck, description: __( 'Signed links and how private files are delivered.', 'gemoffload' ) },
	{ key: 'backups', label: __( 'Backups', 'gemoffload' ), icon: DatabaseBackup, description: __( 'Back up this site to storage of your own and restore it.', 'gemoffload' ) },
	{ key: 'appearance', label: __( 'Appearance', 'gemoffload' ), icon: Palette, description: __( 'How these screens look.', 'gemoffload' ) },
];

const tab = ( key ) => TABS.find( ( t ) => t.key === key );

// The sidebar's groups, in order.
const GROUPS = [
	{ key: 'storage', label: __( 'Storage', 'gemoffload' ), tabs: [ tab( 'connection' ), tab( 'media' ), tab( 'contexts' ) ] },
	{ key: 'protection', label: __( 'Protection', 'gemoffload' ), tabs: [ tab( 'security' ), tab( 'backups' ) ] },
	{ key: 'preferences', label: __( 'Preferences', 'gemoffload' ), tabs: [ tab( 'appearance' ) ] },
];

/**
 * What "Find a setting" can reach. `id` is the anchor the group or row carries
 * (gos-setting-<id>); `keywords` are other words someone might type.
 */
const searchEntries = ( meta ) => {
	const products = [ ...new Set( ( meta?.contexts || [] ).filter( ( c ) => c.source !== 'GemOffload' ).map( ( c ) => c.product ) ) ];
	return [
		{ id: 'cloud-storage', tab: 'connection', label: __( 'Cloud storage on or off', 'gemoffload' ), keywords: 'switch enable disable' },
		{ id: 'provider', tab: 'connection', label: __( 'Provider', 'gemoffload' ), keywords: 'cloudflare r2 amazon s3 wasabi backblaze minio digitalocean custom' },
		{ id: 'endpoint', tab: 'connection', label: __( 'Endpoint, region and jurisdiction', 'gemoffload' ), keywords: 'url path style' },
		{ id: 'access-key', tab: 'connection', label: __( 'Account ID, access key and secret', 'gemoffload' ), keywords: 'token credentials password wp-config database account' },
		{ id: 'buckets', tab: 'connection', label: __( 'Buckets and public URL', 'gemoffload' ), keywords: 'public private cdn domain r2.dev' },
		{ id: 'test', tab: 'connection', label: __( 'Test connection', 'gemoffload' ), keywords: 'probe check' },
		{ id: 'offload-new', tab: 'media', label: __( 'Offload new uploads', 'gemoffload' ), keywords: 'upload automatic' },
		{ id: 'local-files', tab: 'media', label: __( 'Local files', 'gemoffload' ), keywords: 'keep remove delete copies sizes disk space offload sync mode' },
		{ id: 'mirror-delete', tab: 'media', label: __( 'Delete the cloud copy too', 'gemoffload' ), keywords: 'mirror delete keep remove' },
		{ id: 'version-files', tab: 'media', label: __( 'Version every upload', 'gemoffload' ), keywords: 'versioning cache cdn rename' },
		{ id: 'path-prefix', tab: 'media', label: __( 'Path prefix', 'gemoffload' ), keywords: 'folder uploads custom' },
		...products.map( ( product ) => ( { id: `product-${ slug( product ) }`, tab: 'contexts', label: product, keywords: 'plugin files integration' } ) ),
		{ id: 'media-contexts', tab: 'contexts', label: __( 'Media library files, public and private', 'gemoffload' ), keywords: 'private media' },
		{ id: 'signed-ttl', tab: 'security', label: __( 'Signed URL lifetime', 'gemoffload' ), keywords: 'expire expiry link time seconds' },
		{ id: 'private-delivery', tab: 'security', label: __( 'Private file delivery', 'gemoffload' ), keywords: 'redirect stream download' },
		{ id: 'secrets', tab: 'connection', label: __( 'How secrets are kept', 'gemoffload' ), keywords: 'wp-config encryption key constant define' },
		{ id: 'backups', tab: 'backups', label: __( 'Backups', 'gemoffload' ), keywords: 'schedule restore destination google drive dropbox ftp sftp' },
		{ id: 'theme', tab: 'appearance', label: __( 'Default theme', 'gemoffload' ), keywords: 'light dark mode' },
	];
};

// PHP sends an empty map as [], and an array drops string keys when saved.
const asMap = ( value ) => ( value && ! Array.isArray( value ) ? value : {} );

const normalize = ( settings ) => {
	const copy = JSON.parse( JSON.stringify( settings ) );
	copy.contexts = asMap( copy.contexts );
	// The active provider's profile is the top-level endpoint and buckets.
	copy.profiles = { ...asMap( copy.profiles ), [ copy.provider ]: { endpoint: copy.endpoint, buckets: copy.buckets } };
	return copy;
};

const toForm = ( data ) => {
	const settings = normalize( data.settings );
	const active = {
		access_key_id: data.credentials.access_key_id || '',
		secret_access_key: data.credentials.secret_access_key || '',
	};
	return {
		settings,
		credentials: { ...active, profiles: { ...asMap( data.credentials.profiles ), [ settings.provider ]: active } },
	};
};

// A provider chosen for the first time starts empty.
const blankConnection = ( provider ) => ( {
	endpoint: { account_id: '', jurisdiction: '', region: provider === 'r2' ? 'auto' : 'us-east-1', url: '', path_style: true },
	buckets: { public: { name: '', public_url: '' }, private: { name: '' } },
} );

/**
 * The form with the active provider's profile updated from the fields being
 * edited, so typing then switching away and back compares as one change.
 */
const withActiveProfile = ( form ) => {
	const { settings, credentials } = form;
	return {
		settings: { ...settings, profiles: { ...settings.profiles, [ settings.provider ]: { endpoint: settings.endpoint, buckets: settings.buckets } } },
		credentials: {
			...credentials,
			profiles: {
				...credentials.profiles,
				[ settings.provider ]: { access_key_id: credentials.access_key_id, secret_access_key: credentials.secret_access_key },
			},
		},
	};
};

/**
 * Each provider keeps its own endpoint, buckets and keys: the current ones
 * are put aside and the chosen provider's are brought back.
 */
const switchProvider = ( form, next ) => {
	const { settings, credentials } = form;
	const current = settings.provider;
	if ( current === next ) {
		return form;
	}
	const profiles = { ...settings.profiles, [ current ]: { endpoint: settings.endpoint, buckets: settings.buckets } };
	const keys = {
		...credentials.profiles,
		[ current ]: { access_key_id: credentials.access_key_id, secret_access_key: credentials.secret_access_key },
	};
	const connection = profiles[ next ] || blankConnection( next );
	const nextKeys = keys[ next ] || { access_key_id: '', secret_access_key: '' };

	return {
		settings: { ...settings, provider: next, endpoint: connection.endpoint, buckets: connection.buckets, profiles },
		credentials: { ...nextKeys, profiles: keys },
	};
};

const setIn = ( obj, path, value ) => {
	const next = Array.isArray( obj ) ? [ ...obj ] : { ...obj };
	if ( path.length === 1 ) {
		next[ path[ 0 ] ] = value;
		return next;
	}
	next[ path[ 0 ] ] = setIn( obj?.[ path[ 0 ] ] ?? {}, path.slice( 1 ), value );
	return next;
};

const AppearanceTab = ( { form, setSetting } ) => {
	const { set } = useThemeMode();
	const mode = form.settings.theme?.default_mode || 'light';
	const choose = ( value ) => {
		setSetting( [ 'theme', 'default_mode' ], value );
		set( value );
	};
	return (
		<SettingsGroup id="theme">
			<SettingRow
				stacked
				label={ __( 'Default theme', 'gemoffload' ) }
				description={ __( 'The mode these screens open in. Each person can still switch with the button in the top bar.', 'gemoffload' ) }
			>
				<div className="grid w-full grid-cols-1 gap-3 md:grid-cols-2">
					<ChoiceCard name="theme" value="light" checked={ mode === 'light' } onChange={ choose } title={ __( 'Light', 'gemoffload' ) } description={ __( 'White surfaces, the WordPress admin look.', 'gemoffload' ) } />
					<ChoiceCard name="theme" value="dark" checked={ mode === 'dark' } onChange={ choose } title={ __( 'Dark', 'gemoffload' ) } description={ __( 'Dark surfaces, easier at night.', 'gemoffload' ) } />
				</div>
			</SettingRow>
		</SettingsGroup>
	);
};

export default function Settings() {
	const dispatch = useDispatch();
	const { data, saving } = useSelector( ( state ) => state.setting );
	const query = useQuery();
	const [ activeTab, setActiveTab ] = useState( query.get( 'tab' ) || 'connection' );
	const [ form, setForm ] = useState( data ? toForm( data ) : null );
	// Set when the server holds a save back until there is a recent backup.
	const [ backupAsk, setBackupAsk ] = useState( null );
	const saved = useRef( data ? JSON.stringify( toForm( data ) ) : '' );

	useEffect( () => {
		dispatch( getSettings() );
	}, [ dispatch ] );

	useEffect( () => {
		if ( data ) {
			const next = toForm( data );
			setForm( next );
			saved.current = JSON.stringify( next );
		}
	}, [ data ] );

	const setSetting = ( path, value ) => setForm( ( f ) => ( { ...f, settings: setIn( f.settings, path, value ) } ) );
	const setCredential = ( key, value ) => setForm( ( f ) => ( { ...f, credentials: { ...f.credentials, [ key ]: value } } ) );

	const setProvider = ( next ) => setForm( ( f ) => switchProvider( f, next ) );

	const isDirty = !! form && JSON.stringify( withActiveProfile( form ) ) !== JSON.stringify( withActiveProfile( JSON.parse( saved.current ) ) );

	const handleSave = async ( acknowledge = false ) => {
		const res = await dispatch( saveSettings( { ...withActiveProfile( form ), ...( acknowledge ? { acknowledge_backup: true } : {} ) } ) );
		if ( res.error ) {
			// Not an error: connecting or moving files needs a backup first.
			if ( res.payload?.code === 'gemoffload_backup_needed' ) {
				setBackupAsk( res.payload );
			}
			return;
		}
		setBackupAsk( null );
		dispatch( getStatus() );
	};

	// Always visible so it can be found; disabled until something changes.
	const saveButton = (
		<button type="button" className="gemoffload-btn gemoffload-btn--primary" onClick={ () => handleSave() } disabled={ ! isDirty || saving }>
			{ saving ? __( 'Saving…', 'gemoffload' ) : __( 'Save changes', 'gemoffload' ) }
		</button>
	);

	// Where a search result points: the tab opens, then the page scrolls to the setting.
	const [ jump, setJump ] = useState( null );

	// Choosing a section from the sidebar starts it at the top.
	const selectTab = ( key ) => {
		setActiveTab( key );
		window.scrollTo( { top: 0 } );
	};

	const tabProps = { form, meta: data, setSetting, setCredential, setProvider, isDirty, saving, onSave: () => handleSave(), onOpenBackups: () => selectTab( 'backups' ), jumpTo: jump?.id };

	// A search result: open its section, then scroll to the setting and flash it.
	const goTo = ( entry ) => {
		setActiveTab( entry.tab );
		setJump( { id: entry.id, at: Date.now() } );
	};
	useEffect( () => {
		if ( ! jump ) {
			return undefined;
		}
		const timer = window.setTimeout( () => {
			const el = document.getElementById( `gos-setting-${ jump.id }` );
			if ( el ) {
				el.scrollIntoView( { behavior: 'smooth', block: 'start' } );
				el.classList.add( 'gemoffload-flash' );
				window.setTimeout( () => el.classList.remove( 'gemoffload-flash' ), 1700 );
			}
		}, 60 );
		return () => window.clearTimeout( timer );
	}, [ jump ] );

	const current = tab( activeTab ) || TABS[ 0 ];

	return (
		<PageLayout title={ __( 'Settings', 'gemoffload' ) } bare>
			<NavigationBlocker when={ isDirty && ! saving } />
			<BackupConfirm
				open={ !! backupAsk }
				backup={ backupAsk?.backup }
				what={ __( 'Saving these settings switches cloud storage on, or starts moving or removing files on this server.', 'gemoffload' ) }
				onConfirm={ () => handleSave( true ) }
				onClose={ () => setBackupAsk( null ) }
				onOpenBackups={ () => {
					setBackupAsk( null );
					selectTab( 'backups' );
				} }
			/>
			<div className="gemoffload-settings-shell">
				<SettingsSidebar groups={ GROUPS } active={ activeTab } onSelect={ selectTab } entries={ searchEntries( data ) } onJump={ goTo } />
				<div className="gemoffload-settings-main">
					{ ! form ? (
						<div className="gemoffload-skeleton mx-auto h-[480px] max-w-[1040px]" />
					) : (
						<SettingsPanel title={ current.label } description={ current.description } actions={ activeTab === 'backups' ? null : saveButton }>
							{ activeTab === 'connection' && <ConnectionTab { ...tabProps } /> }
							{ activeTab === 'media' && <MediaTab { ...tabProps } /> }
							{ activeTab === 'security' && <SecurityTab { ...tabProps } /> }
							{ activeTab === 'contexts' && <ProductsTab { ...tabProps } /> }
							{ activeTab === 'backups' && (
								<div id="gos-setting-backups">
									<BackupsTab { ...tabProps } />
								</div>
							) }
							{ activeTab === 'appearance' && <AppearanceTab { ...tabProps } /> }
						</SettingsPanel>
					) }
				</div>
			</div>
		</PageLayout>
	);
}
