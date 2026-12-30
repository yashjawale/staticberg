/**
 * What a build found, grouped by what to do about it.
 */
import { __, _n, sprintf } from '@wordpress/i18n';
import { Card, CollapsibleCard, Link } from '@wordpress/ui';
import type { Problem } from '../../types';

/**
 * Lists problems with where to fix them.
 *
 * @param props          Component properties.
 * @param props.problems Problems of one category.
 */
function ProblemList( { problems }: { problems: Problem[] } ) {
	return (
		<ul className="staticberg-problems">
			{ problems.map( ( problem ) => (
				<li key={ `${ problem.code }:${ problem.target }` }>
					<div>
						<strong>{ problem.title }</strong>
						<p>{ problem.detail }</p>
						{ problem.pageCount > 1 &&
							problem.category !== 'adjusted' && (
								<p>
									{ sprintf(
										/* translators: %d: number of pages. */
										_n(
											'This appears on %d page, but you only need to fix it once.',
											'This appears on %d pages, but you only need to fix it once.',
											problem.pageCount,
											'staticberg'
										),
										problem.pageCount
									) }
								</p>
							) }
						{ problem.note && <p>{ problem.note }</p> }
					</div>
					{ problem.editUrl && (
						<Link href={ problem.editUrl }>
							{ problem.editLabel }
						</Link>
					) }
				</li>
			) ) }
		</ul>
	);
}

export function ProblemSections( { problems }: { problems: Problem[] } ) {
	const sections = [
		{
			category: 'must_fix',
			/* translators: %d: number of problems. */
			title: __( 'Must fix (%d)', 'staticberg' ),
		},
		{
			category: 'unsupported',
			/* translators: %d: number of problems. */
			title: __( 'Won’t work on a static site (%d)', 'staticberg' ),
		},
	];
	const adjusted = problems.filter(
		( { category } ) => category === 'adjusted'
	);

	return (
		<>
			{ sections.map( ( { category, title } ) => {
				const found = problems.filter(
					( problem ) => problem.category === category
				);
				return found.length === 0 ? null : (
					<Card.Root key={ category }>
						<Card.Content>
							<h3>{ sprintf( title, found.length ) }</h3>
							<ProblemList problems={ found } />
						</Card.Content>
					</Card.Root>
				);
			} ) }
			{ adjusted.length > 0 && (
				<CollapsibleCard.Root>
					<CollapsibleCard.Header>
						<h3>
							{ sprintf(
								/* translators: %d: number of adjustments. */
								__( 'Adjusted for you (%d)', 'staticberg' ),
								adjusted.length
							) }
						</h3>
					</CollapsibleCard.Header>
					<CollapsibleCard.Content>
						<ProblemList problems={ adjusted } />
					</CollapsibleCard.Content>
				</CollapsibleCard.Root>
			) }
		</>
	);
}
