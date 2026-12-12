<?php

/*
 * This file is part of linkrobins/support.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace LinkRobins\Services;

/** Stands in for the services extension's Secrets, which opens `sealed:` values. */
class Secrets
{
    public function open(string $value): string
    {
        if ($value === 'sealed:broken') {
            throw new \RuntimeException('cannot open');
        }

        return str_starts_with($value, 'sealed:') ? 'sk-ant-from-services' : $value;
    }
}
