<?php
/** Exercise the diagnostic contract against the real, separately installed Mozart. */
declare(strict_types=1);

$probe = $argv[1];
$autoload = $argv[2] ?? '/mozart/vendor/autoload.php';
$stage = sys_get_temp_dir() . '/swsl-mozart-probe-' . bin2hex(random_bytes(8));
mkdir($stage, 0700, true);
$cases = [
	'rsa-cycle' => ['web-token/jwt-rsa15', 'web-token/jwt-library', false, null],
	'unsecured-cycle' => ['web-token/jwt-unsecured', 'web-token/jwt-library', false, null],
	'acyclic' => ['web-token/jwt-rsa15', null, false, 'Upstream cycle behavior changed'],
	'unknown-cycle' => ['test/unknown', 'web-token/jwt-library', false, 'OidcMozartCycle: Recursive upstream package discovery'],
	'unresolved' => ['test/missing', null, false, "Couldn't load package based on provided slug: test/missing"],
	'virtual-now-resolves' => ['web-token/jwt-rsa15', 'web-token/jwt-library', true, 'Upstream virtual-package behavior changed'],
];
try {
	foreach ($cases as $case => [$dependency, $back, $virtualExists, $expectedError]) {
		$project = $stage . '/' . $case;
		$manifests = [
			'' => ['name' => 'test/root', 'require' => ['web-token/jwt-library' => '*'], 'extra' => ['mozart' => ['dep_namespace' => 'Test\\', 'dep_directory' => '/scoped/', 'classmap_directory' => '/scoped/']]],
			'/vendor/web-token/jwt-library' => ['name' => 'web-token/jwt-library', 'require' => [$dependency => '*']],
		];
		if ($dependency !== 'test/missing') {
			$manifests['/vendor/' . $dependency] = ['name' => $dependency, 'require' => $back === null ? [] : [$back => '*']];
		}
		if ($virtualExists) {
			$manifests['/vendor/psr/http-client-implementation'] = ['name' => 'psr/http-client-implementation'];
		}
		foreach ($manifests as $path => $manifest) {
			mkdir($project . $path, 0700, true);
			file_put_contents($project . $path . '/composer.json', json_encode($manifest, JSON_THROW_ON_ERROR));
		}
		$process = proc_open([PHP_BINARY, '-d', 'memory_limit=32M', '-d', 'max_execution_time=10', $probe, $project, $autoload], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
		if (!is_resource($process)) {
			throw new RuntimeException('Cannot start diagnostic subprocess.');
		}
		$output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
		fclose($pipes[1]);
		fclose($pipes[2]);
		$status = proc_close($process);
		$expectedCycle = 'UPSTREAM LIMITATION: recursive PackageFinder cycle: web-token/jwt-library -> ' . $dependency . ' -> web-token/jwt-library';
		$virtualMessage = 'UPSTREAM LIMITATION: PackageFinder cannot resolve psr/http-client-implementation; the project adapter must handle it.';
		$expectedOutput = $expectedCycle . "\n" . $virtualMessage . "\n";
		if ($expectedError === null ? ($status !== 0 || $output !== $expectedOutput) : ($status === 0 || !str_contains($output, $expectedError) || str_contains($output, $virtualMessage))) {
			throw new RuntimeException($case . ' diagnostic contract failed (exit ' . $status . '): ' . substr($output, 0, 2000));
		}
		echo 'PASS Mozart diagnostic contract: ' . $case . "\n";
	}
	echo "PASS Mozart diagnostic contract: 6 cases, no skips\n";
} finally {
	$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($stage, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
	foreach ($files as $file) {
		$file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
	}
	rmdir($stage);
}
