<?php

namespace Benson\LaravelFirebird\Concerns;

use Illuminate\Support\Str;

trait NormalizesObjectNames
{
    /**
     * Normalize a database object lookup for legacy uppercase schemas.
     *
     * Firebird stores every unquoted identifier in uppercase, so lookups are
     * uppercased when identifiers are emitted unquoted, even if
     * uppercase_identifiers is not enabled.
     *
     * @param  string  $name
     * @return string
     */
    protected function normalizeObjectName($name)
    {
        return $this->connection->getConfig('uppercase_identifiers', false) === true
            || $this->connection->getConfig('quote_identifiers') === false
            ? Str::upper($name)
            : $name;
    }
}
