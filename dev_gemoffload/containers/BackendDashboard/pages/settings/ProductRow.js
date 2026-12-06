import React from 'react';
import { Blocks, ChevronDown, CirclePlay, Code, GraduationCap, Image, ListChecks, Lock, Puzzle, SquareKanban, Store, Users, Workflow } from 'lucide-react';
import { __ } from '@wordpress/i18n';

const ICONS = {
	'Academy LMS': GraduationCap,
	StoreEngine: Store,
	aBlocks: Blocks,
	Zaplane: Workflow,
	ZenCommunity: Users,
	TruePlayer: CirclePlay,
	QuizPress: ListChecks,
	GemBoards: SquareKanban,
	developer: Code,
	media: Image,
	'media-private': Lock,
};

export const BuiltIn = () => (
	<span className="whitespace-nowrap rounded-full bg-[var(--gemoffload-primary)] px-2 py-0.5 text-[11px] font-medium leading-[1.4] text-white">
		{ __( 'Built in', 'gemoffload' ) }
	</span>
);

export const ThirdParty = () => (
	<span className="whitespace-nowrap rounded-full border border-[var(--gemoffload-border-color)] px-2 py-0.5 text-[11px] font-medium leading-[1.4] text-[var(--gemoffload-font-secondary-color)]">
		{ __( 'Third-party integration', 'gemoffload' ) }
	</span>
);

/** A titled list: one card, one row for each entry. */
export const ProductSection = ( { id, title, count, children } ) => (
	<div className="gemoffload-group" id={ id ? `gos-setting-${ id }` : undefined }>
		<div className="gemoffload-group__head flex items-center gap-2">
			<h3 className="gemoffload-group__title">{ title }</h3>
			{ count > 0 && <span className="gemoffload-products__count">{ count }</span> }
		</div>
		<div className="gemoffload-setting-card is-flush">{ children }</div>
	</div>
);

/**
 * One entry: icon, name and state on the left, its controls on the right.
 * With children the row opens and closes them; without, it keeps the arrow's
 * space so the controls of every row line up. `muted` is for what is not in use.
 */
export const ProductRow = ( { id, icon, title, builtIn = false, thirdParty = false, summary, muted = false, aside, open = false, onToggle, children } ) => {
	const Icon = ICONS[ icon ] || Puzzle;
	const expandable = !! onToggle;
	const main = (
		<>
			<span className={ `gemoffload-products__icon${ muted ? ' is-muted' : '' }` } aria-hidden="true">
				<Icon size={ 20 } strokeWidth={ 1.8 } />
			</span>
			<span className="min-w-0">
				<span className="flex flex-wrap items-center gap-2 text-[14px] font-semibold">
					{ title }
					{ builtIn && <BuiltIn /> }
					{ thirdParty && <ThirdParty /> }
				</span>
				<span className="mt-0.5 block max-w-[520px] text-[13px] font-normal leading-[1.5] text-[var(--gemoffload-font-secondary-color)]">{ summary }</span>
			</span>
		</>
	);

	return (
		<div className={ `gemoffload-products__item${ open ? ' is-open' : '' }` } id={ id ? `gos-setting-${ id }` : undefined }>
			<div className="gemoffload-products__head">
				{ expandable ? (
					<button type="button" className="gemoffload-collapse__toggle gemoffload-products__main !gap-4" onClick={ onToggle } aria-expanded={ open }>
						{ main }
					</button>
				) : (
					<div className="gemoffload-products__main flex min-w-0 flex-1 items-center gap-4">{ main }</div>
				) }
				<div className="gemoffload-products__aside">{ aside }</div>
				{ expandable ? (
					// The name beside it already opens the row for keyboards and screen readers.
					<button type="button" className="gemoffload-products__arrow" onClick={ onToggle } tabIndex={ -1 } aria-hidden="true">
						<ChevronDown size={ 18 } />
					</button>
				) : (
					<span className="gemoffload-products__spacer" aria-hidden="true" />
				) }
			</div>
			{ open && <div className="gemoffload-products__body">{ children }</div> }
		</div>
	);
};
