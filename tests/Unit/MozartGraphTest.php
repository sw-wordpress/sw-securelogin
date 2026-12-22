<?php
/** Build metadata resolution without Docker, network or dependency code loading. */
declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use SW\Securelogin\Build\MozartGraph;

require_once dirname(__DIR__, 2) . '/bin/mozart-graph.php';

final class MozartGraphTest extends TestCase {
	public function testVirtualDependenciesIncludeEveryInstalledProviderInDependencyOrder(): void {
		$graph = (new MozartGraph())->resolve([
			['name' => 'test/consumer', 'require' => ['psr/client-implementation' => '^1', 'php' => '^8.2', 'ext-curl' => '*']],
			['name' => 'test/provider-a', 'provide' => ['psr/client-implementation' => '1.0']],
			['name' => 'test/provider-b', 'provide' => ['psr/client-implementation' => '*']],
			['name' => 'test/otherwise-unused'],
		]);
		$this->assertSame(['test/provider-a', 'test/provider-b', 'test/consumer', 'test/otherwise-unused'], array_keys($graph));
		$this->assertSame(['test/provider-a', 'test/provider-b'], $graph['test/consumer']);
	}

	public function testInstalledConcretePackageTakesPrecedenceOverVirtualProviders(): void {
		$graph = (new MozartGraph())->resolve([
			['name' => 'test/consumer', 'require' => ['test/library' => '^1']],
			['name' => 'test/library'],
			['name' => 'test/other', 'provide' => ['test/library' => '*']],
		]);
		$this->assertSame(['test/library'], $graph['test/consumer']);
		$this->assertArrayHasKey('test/other', $graph);
	}

	public function testReplacedPackagesResolveToTheInstalledReplacement(): void {
		$graph = (new MozartGraph())->resolve([
			['name' => 'test/consumer', 'require' => ['test/old' => '^1']],
			['name' => 'test/replacement', 'replace' => ['test/old' => 'self.version']],
		]);
		$this->assertSame(['test/replacement'], $graph['test/consumer']);
	}

	public function testMissingRequirementFailsInsteadOfSilentlyDroppingAPackage(): void {
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('Unresolved installed requirement: test/missing');
		(new MozartGraph())->resolve([['name' => 'test/consumer', 'require' => ['test/missing' => '*']]]);
	}

	public function testCycleIsOneContiguousGroupAfterAllItsOutgoingDependencies(): void {
		$graph = (new MozartGraph())->resolve([
			['name' => 'test/consumer', 'require' => ['test/a' => '*']],
			['name' => 'test/a', 'require' => ['test/b' => '*', 'test/z-outside' => '*']],
			['name' => 'test/b', 'require' => ['test/a' => '*']],
			['name' => 'test/z-outside'],
		]);
		$this->assertSame(['test/z-outside', 'test/a', 'test/b', 'test/consumer'], array_keys($graph));
		$this->assertSame(['test/b', 'test/z-outside'], $graph['test/a']);
		$this->assertSame(['test/a'], $graph['test/b']);
	}

	public function testSelfRequirementsAndVirtualProviderCyclesRetainEveryEdge(): void {
		$records = [
			['name' => 'test/a', 'require' => ['test/a' => '*', 'virtual/b' => '*']],
			['name' => 'test/b', 'provide' => ['virtual/b' => '*'], 'require' => ['test/a' => '*']],
			['name' => 'test/c', 'provide' => ['virtual/b' => '*']],
			['name' => 'test/no-deps'],
		];
		$expected = [
			'test/c' => [],
			'test/a' => ['test/a', 'test/b', 'test/c'],
			'test/b' => ['test/a'],
			'test/no-deps' => [],
		];
		$this->assertSame($expected, (new MozartGraph())->resolve($records));
		$this->assertSame($expected, (new MozartGraph())->resolve(array_reverse($records)));
	}

	public function testAllThreePackageGraphsPreserveEdgesAndComponentOrder(): void {
		$names = ['test/a', 'test/b', 'test/c'];
		for ($mask = 0; $mask < 512; ++$mask) {
			$records = [];
			$edges = [];
			foreach ($names as $from => $name) {
				$requirements = [];
				foreach ($names as $to => $dependency) {
					if ($mask & (1 << ($from * 3 + $to))) {
						$requirements[$dependency] = '*';
					}
				}
				$records[] = ['name' => $name, 'require' => $requirements];
				$edges[$name] = array_keys($requirements);
			}
			$graph = (new MozartGraph())->resolve($records);
			$actualEdges = $graph;
			ksort($actualEdges, SORT_STRING);
			$this->assertSame($edges, $actualEdges, 'Every package and edge is retained.');
			$this->assertGraphComponentOrder($graph);
			foreach ($records as &$record) {
				$record['require'] = array_reverse($record['require'], true);
			}
			unset($record);
			$this->assertSame($graph, (new MozartGraph())->resolve(array_reverse($records)));
		}
	}

	public function testLockedOidcInventoryIsCompleteAndDeterministicAcrossInputOrders(): void {
		$lock = json_decode(file_get_contents(dirname(__DIR__) . '/Spikes/Oidc/composer.lock'), true, 512, JSON_THROW_ON_ERROR);
		$records = $lock['packages'];
		$graph = (new MozartGraph())->resolve($records);
		$names = array_column($records, 'name');
		sort($names, SORT_STRING);
		$actual = array_keys($graph);
		sort($actual, SORT_STRING);
		$this->assertSame($names, $actual, 'Every locked package must be processed exactly once.');
		$this->assertContains('web-token/jwt-rsa15', $graph['web-token/jwt-library']);
		$this->assertContains('web-token/jwt-unsecured', $graph['web-token/jwt-library']);
		$this->assertContains('web-token/jwt-library', $graph['web-token/jwt-rsa15']);
		$this->assertContains('web-token/jwt-library', $graph['web-token/jwt-unsecured']);
		$this->assertGraphComponentOrder($graph);
		foreach ([array_reverse($records), array_merge(array_slice($records, 7), array_slice($records, 0, 7))] as $permutation) {
			foreach ($permutation as &$record) {
				foreach (['require', 'provide', 'replace'] as $field) {
					if (isset($record[$field])) {
						$record[$field] = array_reverse($record[$field], true);
					}
				}
			}
			unset($record);
			$this->assertSame($graph, (new MozartGraph())->resolve($permutation));
		}
	}

	/** Independent transitive-closure oracle: no shared SCC traversal implementation. */
	private function assertGraphComponentOrder(array $graph): void {
		$reachable = [];
		foreach ($graph as $name => $dependencies) {
			$reachable[$name] = array_fill_keys(array_merge([$name], $dependencies), true);
		}
		foreach (array_keys($graph) as $via) {
			foreach (array_keys($graph) as $from) {
				if (isset($reachable[$from][$via])) {
					$reachable[$from] += $reachable[$via];
				}
			}
		}
		$positions = array_flip(array_keys($graph));
		foreach ($graph as $name => $dependencies) {
			$component = [];
			foreach (array_keys($graph) as $candidate) {
				if (isset($reachable[$name][$candidate], $reachable[$candidate][$name])) {
					$component[] = $candidate;
				}
			}
			$expected = $component;
			sort($expected, SORT_STRING);
			$this->assertSame($expected, $component, 'Component members use lexical order.');
			$start = $positions[$component[0]];
			$this->assertSame($component, array_slice(array_keys($graph), $start, count($component)), 'A cyclic component must be contiguous.');
			foreach ($dependencies as $dependency) {
				if (!in_array($dependency, $component, true)) {
					$this->assertLessThan($start, $positions[$dependency], 'External dependencies precede the entire component.');
				}
			}
		}
	}

	public function testMalformedAndDuplicateNamesFail(): void {
		foreach ([[], [['name' => '../escape']], [['name' => 'test/../../escape']], [['name' => 1]], [['name' => 'test/a'], ['name' => 'test/a']]] as $records) {
			if ([] === $records) {
				$this->assertSame([], (new MozartGraph())->resolve($records));
				continue;
			}
			try {
				(new MozartGraph())->resolve($records);
			} catch (RuntimeException $expected) {
				$this->assertSame('Invalid or duplicate installed package name.', $expected->getMessage());
				continue;
			}
			$this->fail('Malformed package name accepted.');
		}
	}

	public function testMalformedRequirementShapesFail(): void {
		foreach (['require', 'provide', 'replace'] as $field) {
			foreach (['bad', ['test/b' => null], ['test/b']] as $value) {
				try {
					(new MozartGraph())->resolve([['name' => 'test/a', $field => $value]]);
				} catch (RuntimeException $expected) {
					$this->assertStringContainsString('Malformed installed package', $expected->getMessage());
					continue;
				}
				$this->fail('Malformed requirements accepted.');
			}
		}
	}

	public function testDiamondDependenciesAreDeterministicAndNotDuplicated(): void {
		$graph = (new MozartGraph())->resolve([
			['name' => 'test/root', 'require' => ['test/left' => '*', 'test/right' => '*']],
			['name' => 'test/left', 'require' => ['test/shared' => '*']],
			['name' => 'test/right', 'require' => ['test/shared' => '*']],
			['name' => 'test/shared'],
		]);
		$this->assertSame(['test/shared', 'test/left', 'test/right', 'test/root'], array_keys($graph));
	}
}
