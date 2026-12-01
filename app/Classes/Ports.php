<?php

namespace App\Classes;

use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * Local ports for app servers (config winux.apps.ports, 8100-8999 by default), one per site.
 */
class Ports
{
	/**
	 * The first port in the range that no site forwards to and nothing listens on.
	 */
	public static function allocate(): int
	{
		[$from, $to] = config('winux.apps.ports', [8100, 8999]);
		$taken = array_flip(static::inUse());

		for ($port = $from; $port <= $to; $port++) {
			if (!isset($taken[$port])) {
				return $port;
			}
		}

		throw new RuntimeException("Every port from $from to $to is taken by a site or another program.");
	}

	/**
	 * Ports winux's sites forward to, and every port something listens on.
	 *
	 * @return int[]
	 */
	public static function inUse(): array
	{
		$ports = collect(Site::all())->map(fn (Site $site) => $site->port())->filter();

		return $ports->merge(static::listening())->unique()->sort()->values()->all();
	}

	/**
	 * TCP ports with a listener, from `ss`. When ss isn't available, each port in the range is tried instead.
	 *
	 * @return int[]
	 */
	public static function listening(): array
	{
		$process = Process::run(['ss', '-Htln']);
		if ($process->failed()) {
			[$from, $to] = config('winux.apps.ports', [8100, 8999]);
			return array_values(array_filter(range($from, $to), fn ($port) => static::accepts($port)));
		}

		$ports = [];
		foreach (explode("\n", $process->output()) as $line) {
			// State Recv-Q Send-Q Local-Address:Port Peer-Address:Port, e.g. LISTEN 0 511 [::]:443 [::]:*
			$columns = preg_split('/\s+/', trim($line));
			if (isset($columns[3]) && preg_match('/:(\d+)$/', $columns[3], $matches)) {
				$ports[] = (int) $matches[1];
			}
		}

		return array_values(array_unique($ports));
	}

	protected static function accepts(int $port): bool
	{
		$socket = @fsockopen('127.0.0.1', $port, $code, $message, 0.05);
		if ($socket === false) {
			return false;
		}

		fclose($socket);
		return true;
	}
}
