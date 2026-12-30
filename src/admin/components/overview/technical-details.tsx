/**
 * Codes, routes, and manifest entries, for whoever needs to diagnose a build.
 */
import { __, sprintf } from '@wordpress/i18n';
import { CollapsibleCard } from '@wordpress/ui';
import type { Job, LastBuild, Problem } from '../../types';

type Props = {
	job: Job | null;
	build: LastBuild | null;
};

/**
 * Lists problems by their stable codes.
 *
 * @param props          Component properties.
 * @param props.problems Problems to list.
 */
function Codes( { problems }: { problems: Problem[] } ) {
	return (
		<ul>
			{ problems.map( ( problem ) => (
				<li key={ `${ problem.code }:${ problem.target }` }>
					<code>{ problem.code }</code> { problem.target }{ ' ' }
					{ problem.pages.join( ', ' ) }
				</li>
			) ) }
		</ul>
	);
}

export function TechnicalDetails( { job, build }: Props ) {
	const failed = job?.status === 'failed' ? job : null;
	if ( ! failed && ! build ) {
		return null;
	}

	return (
		<CollapsibleCard.Root>
			<CollapsibleCard.Header>
				<h3>{ __( 'Technical details', 'staticberg' ) }</h3>
			</CollapsibleCard.Header>
			<CollapsibleCard.Content>
				<div className="staticberg-technical">
					{ failed && (
						<>
							<p>
								{ sprintf(
									/* translators: %s: build identifier. */
									__( 'Failed build %s', 'staticberg' ),
									failed.id
								) }
							</p>
							<Codes problems={ failed.problems } />
						</>
					) }
					{ build && (
						<>
							<p>
								{ sprintf(
									/* translators: %s: build identifier. */
									__(
										'Last successful build %s. Its ZIP includes these files and staticberg-manifest.json.',
										'staticberg'
									),
									build.id
								) }
							</p>
							<ul>
								{ build.routes.map( ( route ) => (
									<li key={ route }>{ route }</li>
								) ) }
							</ul>
							{ build.warnings.length > 0 && (
								<>
									<p>
										{ __(
											'Manifest warnings',
											'staticberg'
										) }
									</p>
									<ul>
										{ build.warnings.map(
											( warning, index ) => (
												<li key={ index }>
													<code>
														{ warning.code }
													</code>{ ' ' }
													{ warning.route }{ ' ' }
													{ warning.target }
												</li>
											)
										) }
									</ul>
								</>
							) }
						</>
					) }
				</div>
			</CollapsibleCard.Content>
		</CollapsibleCard.Root>
	);
}
