<?php

declare(strict_types=1);

namespace Mercurius\Llm;

/**
 * How the agent names itself to a provider: `User-Agent: Mercurius/<version>`, the address and the title of the
 * project. Where Hermes names itself, the agent names itself; a setting cannot change it.
 *
 * spec: packages/llm/BRIEF.md#идентификатор-клиента
 *
 * ref: references/hermes-agent/plugins/model-providers/fireworks/__init__.py@e96221fa:L37-L41 (default_headers) — the
 *      referer, the title and the user agent of the agent itself
 */
final class ClientIdentity
{
    public const PROJECT_URL = 'https://mercurius.opencck.org';
    public const PROJECT_NAME = 'Mercurius';

    /**
     * The user agent of the agent; anything but a plain version becomes "dev", so a setting cannot carry text there.
     *
     * @return array{user-agent: non-empty-string}
     */
    public static function headers(string $version): array
    {
        $version = \preg_match('/^[A-Za-z0-9][A-Za-z0-9._+-]{0,63}$/', $version) === 1 ? $version : 'dev';

        return ['user-agent' => self::PROJECT_NAME . '/' . $version];
    }
}
