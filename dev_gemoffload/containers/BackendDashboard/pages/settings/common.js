import React from 'react';
import { __ } from '@wordpress/i18n';
import { Lock } from 'lucide-react';

/** A DOM-safe word for an anchor, from a product name. */
export const slug = ( text ) => String( text ).toLowerCase().replace( /[^a-z0-9]+/g, '-' ).replace( /^-|-$/g, '' );

/** define() lines with their comments lined up. */
export const defines = ( rows ) => {
	const width = Math.max( ...rows.map( ( [ name, value ] ) => `define( '${ name }', '${ value }' );`.length ) ) + 2;
	return rows
		.map( ( [ name, value, comment ] ) => {
			const line = `define( '${ name }', '${ value }' );`;
			return comment ? `${ line.padEnd( width ) }// ${ comment }` : line;
		} )
		.join( '\n' );
};

export const SectionTitle = ( { title, description } ) => (
	<div className="mb-4">
		<h3 className="text-[15px] font-semibold text-[var(--gemoffload-font-color)]">{ title }</h3>
		{ description && <p className="mt-1 text-[13px] leading-[1.5] text-[var(--gemoffload-font-secondary-color)]">{ description }</p> }
	</div>
);

/**
 * The large card of a settings screen: its title and description on the left,
 * its actions (Save) on the right, a rule, then the groups.
 */
export const SettingsPanel = ( { title, description, actions, children } ) => (
	<section className="gemoffload-panel">
		<header className="gemoffload-panel__head">
			<div className="min-w-0">
				<h2 className="gemoffload-panel__title">{ title }</h2>
				{ description && <p className="gemoffload-panel__desc">{ description }</p> }
			</div>
			{ actions && <div className="gemoffload-panel__actions">{ actions }</div> }
		</header>
		<div className="gemoffload-panel__body">{ children }</div>
	</section>
);

/**
 * A titled group: heading and description above a bordered card of rows.
 * `id` lets the settings search scroll to it.
 */
export const SettingsGroup = ( { id, title, description, flush = false, children } ) => (
	<div className="gemoffload-group" id={ id ? `gos-setting-${ id }` : undefined }>
		{ ( title || description ) && (
			<div className="gemoffload-group__head">
				{ title && <h3 className="gemoffload-group__title">{ title }</h3> }
				{ description && <p className="gemoffload-group__desc">{ description }</p> }
			</div>
		) }
		<div className={ `gemoffload-setting-card${ flush ? ' is-flush' : '' }` }>{ children }</div>
	</div>
);

/**
 * One setting: label and description on the left, the control on the right.
 * `stacked` puts the control under the text, for wide content such as cards and
 * code. `input` gives a text field or select its width. `locked` marks a value
 * set in wp-config.php.
 */
export const SettingRow = ( { id, label, htmlFor, description, required, locked, badge, stacked = false, input = false, children } ) => (
	<div className={ `gemoffload-setting-row${ stacked ? ' is-stacked' : '' }` } id={ id ? `gos-setting-${ id }` : undefined }>
		{ ( label || description ) && (
			<div className="gemoffload-setting-row__text">
				{ label && (
					<div className="gemoffload-setting-row__label">
						{ htmlFor ? <label htmlFor={ htmlFor }>{ label }</label> : <span>{ label }</span> }
						{ required && <span className="text-[var(--gemoffload-danger)]">*</span> }
						{ badge }
						{ locked && (
							<span
								className="inline-flex items-center gap-1 rounded-full bg-[var(--gemoffload-secondary-color)] px-2 py-0.5 text-[11px] font-medium text-[var(--gemoffload-font-secondary-color)]"
								title={ __( 'Set by a constant in wp-config.php', 'gemoffload' ) }
							>
								<Lock size={ 11 } />
								wp-config.php
							</span>
						) }
					</div>
				) }
				{ description && <p className="gemoffload-setting-row__desc">{ description }</p> }
			</div>
		) }
		{ children && <div className={ `gemoffload-setting-row__control${ input ? ' is-input' : '' }` }>{ children }</div> }
	</div>
);

/**
 * A radio choice laid out as a card: title, explanation, selected border.
 */
export const ChoiceCard = ( { name, value, checked, onChange, title, description, badge } ) => (
	<label
		className={ `flex cursor-pointer items-start gap-3 rounded-[8px] border p-4 transition-colors ${
			checked ? 'border-[var(--gemoffload-primary)] bg-[var(--gemoffload-second-primary)]' : 'border-[var(--gemoffload-border-color)] hover:bg-[var(--gemoffload-secondary-color)]'
		}` }
	>
		<input type="radio" name={ name } value={ value } checked={ checked } onChange={ () => onChange( value ) } className="mt-1" />
		<span className="min-w-0">
			<span className="flex items-center gap-2 text-[14px] font-semibold text-[var(--gemoffload-font-color)]">
				{ title }
				{ badge && (
					<span className="rounded-full bg-[var(--gemoffload-success-bg)] px-2 py-0.5 text-[11px] font-medium text-[var(--gemoffload-success)]">{ badge }</span>
				) }
			</span>
			<span className="mt-1 block text-[13px] leading-[1.5] text-[var(--gemoffload-font-secondary-color)]">{ description }</span>
		</span>
	</label>
);
