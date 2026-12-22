<?php
/** Build-only graph of the complete, already resolved Composer installation. */
declare(strict_types=1);

namespace SW\Securelogin\Build;

use RuntimeException;

final class MozartGraph {
	/** Resolve installed providers, preserving every installed package (no solver/scoping exclusions).
	 *
	 * Composer has already selected versions. All installed providers of a virtual
	 * requirement are included, so ambiguous providers cannot silently escape scoping.
	 *
	 * @param list<array<string, mixed>> $records Composer installed package records.
	 * @return array<string, list<string>> Component-dependency-first map, without platform packages.
	 * @throws RuntimeException For malformed or unresolved installed metadata.
	 */
	public function resolve( array $records ): array {
		$packages = array();
		$providers = array();
		foreach ( $records as $record ) {
			$name = $record['name'] ?? null;
			if ( ! is_string( $name ) || ! preg_match( '~^[a-z0-9][a-z0-9_.-]*/[a-z0-9][a-z0-9_.-]*$~D', $name ) || isset( $packages[ $name ] ) ) {
				throw new RuntimeException( 'Invalid or duplicate installed package name.' );
			}
			$packages[ $name ] = $record;
			foreach ( array( 'provide', 'replace' ) as $field ) {
				foreach ( $this->requirements( $record, $field ) as $virtual ) {
					$providers[ $virtual ][] = $name;
				}
			}
		}
		$graph = array();
		foreach ( $packages as $name => $record ) {
			$dependencies = array();
			foreach ( $this->requirements( $record, 'require' ) as $requirement ) {
				if ( ! str_contains( $requirement, '/' ) ) {
					continue; // PHP/extensions/Composer APIs are verified by Composer, not scoped.
				}
				$matches = isset( $packages[ $requirement ] ) ? array( $requirement ) : ( $providers[ $requirement ] ?? array() );
				if ( ! $matches ) {
					throw new RuntimeException( 'Unresolved installed requirement: ' . $requirement );
				}
				foreach ( $matches as $match ) {
					$dependencies[ $match ] = true;
				}
			}
			$graph[ $name ] = array_keys( $dependencies );
		}
		ksort( $graph, SORT_STRING );
		foreach ( $graph as &$dependencies ) {
			sort( $dependencies, SORT_STRING );
		}
		unset( $dependencies );
		$sorted = array();
		foreach ( $this->components( $graph ) as $component ) {
			foreach ( $component as $name ) {
				$sorted[ $name ] = $graph[ $name ];
			}
		}
		return $sorted;
	}

	/** @param array<string, mixed> $record
	 * @return list<string>
	 */
	private function requirements( array $record, string $field ): array {
		$values = $record[ $field ] ?? array();
		if ( ! is_array( $values ) ) {
			throw new RuntimeException( 'Malformed installed package requirements.' );
		}
		foreach ( $values as $name => $constraint ) {
			if ( ! is_string( $name ) || ! is_string( $constraint ) ) {
				throw new RuntimeException( 'Malformed installed package requirement.' );
			}
		}
		return array_keys( $values );
	}

	/** Tarjan's SCC traversal emits dependencies before their consumers.
	 *
	 * A cycle has no package-level topological order: emit its members together,
	 * lexically sorted, only after all dependencies outside that component.
	 *
	 * @param array<string, list<string>> $graph Canonically ordered graph.
	 * @return list<list<string>> Dependency-first strongly connected components.
	 */
	private function components( array $graph ): array {
		$indices = array();
		$lowlinks = array();
		$stack = array();
		$active = array();
		$components = array();
		$visit = function ( string $name ) use ( &$visit, $graph, &$indices, &$lowlinks, &$stack, &$active, &$components ): void {
			$indices[ $name ] = count( $indices );
			$lowlinks[ $name ] = $indices[ $name ];
			$stack[] = $name;
			$active[ $name ] = true;
			foreach ( $graph[ $name ] as $dependency ) {
				if ( ! isset( $indices[ $dependency ] ) ) {
					$visit( $dependency );
					$lowlinks[ $name ] = min( $lowlinks[ $name ], $lowlinks[ $dependency ] );
				} elseif ( isset( $active[ $dependency ] ) ) {
					$lowlinks[ $name ] = min( $lowlinks[ $name ], $indices[ $dependency ] );
				}
			}
			if ( $lowlinks[ $name ] !== $indices[ $name ] ) {
				return;
			}
			$component = array();
			do {
				$member = array_pop( $stack );
				unset( $active[ $member ] );
				$component[] = $member;
			} while ( $member !== $name );
			sort( $component, SORT_STRING );
			$components[] = $component;
		};
		foreach ( array_keys( $graph ) as $name ) {
			if ( ! isset( $indices[ $name ] ) ) {
				$visit( $name );
			}
		}
		return $components;
	}
}