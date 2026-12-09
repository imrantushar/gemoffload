import React, { useState } from 'react';
import { __ } from '@wordpress/i18n';
import CodeBlock from '@GOSComponents/CodeBlock';
import { ProductRow, ProductSection } from './ProductRow';

const FILES_SNIPPET = `<?php
// In your plugin. Files your plugin keeps in its own folder.
add_action( 'gemoffload/loaded', function () {
	\\GemOffload\\Manager::register_context( 'acme-forms.uploads', [
		'label'        => 'Form uploads',
		'product'      => 'Acme Forms',        // The name shown on this screen.
		'description'  => 'Files visitors send through Acme Forms.',
		'visibility'   => 'private',
		'locked'       => [ 'visibility' ],
		'remove_local' => true,                 // Delete the server copy once it is stored.
		'opt_in'       => true,                 // Off until an administrator switches it on.
		'can_access'   => function ( $item, $user_id ) {
			return acme_forms_user_can_open( $user_id, (int) $item->source_id );
		},
	] );
} );

// After you save a file:
if ( class_exists( '\\GemOffload\\Manager' ) && \\GemOffload\\Manager::available() ) {
	\\GemOffload\\Manager::upload( $path, \\GemOffload\\Ref::of( 'acme-forms.uploads', $entry_id ) );
}`;

const MEDIA_SNIPPET = `<?php
// In your plugin. Media library files that should stay private.
add_filter( 'gemoffload/third_party_integrations', function ( $integrations ) {
	$integrations[] = [
		'key'         => 'acme-forms.uploads',   // Unique, lower case.
		'plugin'      => 'Acme Forms',           // The name shown on this screen.
		'label'       => 'Form uploads',
		'description' => 'Files visitors send through Acme Forms.',
		'detected'    => defined( 'ACME_FORMS_VERSION' ),

		// Why this file is private: one line each, or an empty array when you don't use it.
		'uses'   => function ( $attachment_id ) {
			return acme_forms_titles_using( $attachment_id );
		},
		// May the current user open it?
		'grants' => function ( $attachment_id ) {
			return acme_forms_user_can_open( get_current_user_id(), $attachment_id );
		},
		// Every attachment you use, for the daily check.
		'attachment_ids' => 'acme_forms_all_attachment_ids',

		// Optional: call $protect( [ $id ] ) when you save a file.
		'hooks' => function ( $protect ) {
			add_action( 'acme_forms_file_saved', function ( $attachment_id ) use ( $protect ) {
				$protect( [ $attachment_id ] );
			} );
		},
	];
	return $integrations;
} );`;

/**
 * For plugin authors: how to make their plugin appear on this screen.
 */
const DeveloperGuide = () => {
	const [ open, setOpen ] = useState( false );
	const [ tab, setTab ] = useState( 'files' );

	return (
		<ProductSection title={ __( 'For plugin developers', 'gemoffload' ) }>
			<ProductRow
				id="developer-guide"
				icon="developer"
				title={ __( 'Add your plugin to GemOffload', 'gemoffload' ) }
				summary={ __( 'Register your plugin\'s files and it shows up here as a third-party integration, with its own switch.', 'gemoffload' ) }
				open={ open }
				onToggle={ () => setOpen( ( v ) => ! v ) }
			>
				<div className="flex flex-col gap-3 p-5">
				<div className="flex flex-wrap gap-2">
					<button type="button" className={ `gemoffload-btn gemoffload-btn--sm ${ tab === 'files' ? 'gemoffload-btn--primary' : 'gemoffload-btn--outline' }` } onClick={ () => setTab( 'files' ) }>
						{ __( 'Files in your own folder', 'gemoffload' ) }
					</button>
					<button type="button" className={ `gemoffload-btn gemoffload-btn--sm ${ tab === 'media' ? 'gemoffload-btn--primary' : 'gemoffload-btn--outline' }` } onClick={ () => setTab( 'media' ) }>
						{ __( 'Private media library files', 'gemoffload' ) }
					</button>
				</div>
				<CodeBlock title="my-plugin.php" code={ tab === 'files' ? FILES_SNIPPET : MEDIA_SNIPPET } maxHeight="420px" />
				<p className="m-0 text-[13px] text-[var(--gemoffload-font-secondary-color)]">
					{ __( 'Full reference: docs/public-api.md in the GemOffload plugin folder.', 'gemoffload' ) }
				</p>
				</div>
			</ProductRow>
		</ProductSection>
	);
};

export default DeveloperGuide;
