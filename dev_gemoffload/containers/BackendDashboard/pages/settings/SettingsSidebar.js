import React, { useState } from 'react';
import { __ } from '@wordpress/i18n';
import { ChevronDown, PanelLeftClose, PanelLeftOpen, Search } from 'lucide-react';

const COLLAPSED_KEY = 'gemoffload-settings-sidebar';

const readCollapsed = () => {
	try {
		return window.localStorage.getItem( COLLAPSED_KEY ) === '1';
	} catch ( e ) {
		return false;
	}
};

/**
 * The settings navigation: sections in groups that fold, a box that finds a
 * setting by name, and a button that shrinks the bar to icons.
 *
 * @param {Object}   props
 * @param {Array}    props.groups   [{ key, label, tabs: [{ key, label, icon }] }]
 * @param {string}   props.active   Active tab key.
 * @param {Function} props.onSelect Called with a tab key.
 * @param {Array}    props.entries  Searchable settings [{ id, tab, label, keywords }].
 * @param {Function} props.onJump   Called with an entry from the search results.
 */
const SettingsSidebar = ( { groups, active, onSelect, entries, onJump } ) => {
	const [ query, setQuery ] = useState( '' );
	const [ folded, setFolded ] = useState( {} );
	const [ collapsed, setCollapsed ] = useState( readCollapsed );

	const toggleCollapsed = () => {
		const next = ! collapsed;
		setCollapsed( next );
		try {
			window.localStorage.setItem( COLLAPSED_KEY, next ? '1' : '0' );
		} catch ( e ) {
			// A browser that blocks storage just forgets the choice.
		}
	};

	const tabLabel = ( key ) => groups.flatMap( ( g ) => g.tabs ).find( ( t ) => t.key === key )?.label || key;

	const words = query.toLowerCase().split( /\s+/ ).filter( Boolean );
	const results = words.length
		? entries.filter( ( entry ) => {
				const haystack = `${ entry.label } ${ entry.keywords || '' } ${ tabLabel( entry.tab ) }`.toLowerCase();
				return words.every( ( w ) => haystack.includes( w ) );
		  } )
		: [];

	return (
		<aside className={ `gemoffload-sidebar${ collapsed ? ' is-collapsed' : '' }` } aria-label={ __( 'Settings sections', 'gemoffload' ) }>
			<div className="gemoffload-sidebar__head">
				<h2 className="gemoffload-sidebar__title">{ __( 'Settings', 'gemoffload' ) }</h2>
				<button
					type="button"
					className="gemoffload-sidebar__collapse"
					onClick={ toggleCollapsed }
					aria-label={ collapsed ? __( 'Expand the sidebar', 'gemoffload' ) : __( 'Collapse the sidebar', 'gemoffload' ) }
					aria-expanded={ ! collapsed }
				>
					{ collapsed ? <PanelLeftOpen size={ 18 } /> : <PanelLeftClose size={ 18 } /> }
				</button>
			</div>

			<div className="gemoffload-sidebar__search">
				<Search size={ 15 } aria-hidden="true" />
				<input
					type="search"
					className="gemoffload-input"
					value={ query }
					onChange={ ( e ) => setQuery( e.target.value ) }
					placeholder={ __( 'Find a setting…', 'gemoffload' ) }
					aria-label={ __( 'Find a setting', 'gemoffload' ) }
				/>
			</div>

			{ words.length > 0 ? (
				<div role="list">
					{ results.length === 0 && <p className="gemoffload-sidebar__empty">{ __( 'No setting matches that.', 'gemoffload' ) }</p> }
					{ results.map( ( entry ) => (
						<button
							key={ entry.id }
							type="button"
							role="listitem"
							className="gemoffload-sidebar__item"
							onClick={ () => {
								setQuery( '' );
								onJump( entry );
							} }
						>
							<span className="gemoffload-sidebar__label">
								{ entry.label }
								<small>{ tabLabel( entry.tab ) }</small>
							</span>
						</button>
					) ) }
				</div>
			) : (
				<nav>
					{ groups.map( ( group ) => {
						const open = ! folded[ group.key ];
						return (
							<div key={ group.key }>
								<button
									type="button"
									className="gemoffload-sidebar__group-button"
									aria-expanded={ open }
									onClick={ () => setFolded( ( f ) => ( { ...f, [ group.key ]: open } ) ) }
								>
									{ group.label }
									<ChevronDown size={ 14 } style={ { transform: open ? 'none' : 'rotate(-90deg)', transition: 'transform .12s' } } />
								</button>
								{ ( open || collapsed ) &&
									group.tabs.map( ( tab ) => {
										const Icon = tab.icon;
										return (
											<button
												key={ tab.key }
												type="button"
												title={ collapsed ? tab.label : undefined }
												aria-current={ active === tab.key ? 'page' : undefined }
												className={ `gemoffload-sidebar__item${ active === tab.key ? ' is-active' : '' }` }
												onClick={ () => onSelect( tab.key ) }
											>
												<Icon size={ 17 } />
												<span className="gemoffload-sidebar__label">{ tab.label }</span>
											</button>
										);
									} ) }
							</div>
						);
					} ) }
				</nav>
			) }
		</aside>
	);
};

export default SettingsSidebar;
