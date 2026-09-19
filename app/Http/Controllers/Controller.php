<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;

abstract class Controller
{
    /**
     * How many rows a listing may return.
     *
     * Most listings validate `per_page` through a FormRequest; a handful read
     * it straight off the query string, where `?per_page=1000000` turns a
     * paginated endpoint back into "select everything and hydrate it" — one
     * cheap request, the whole table in memory. This clamps those to the same
     * ceiling the validated ones use, and ignores a value that isn't a
     * positive number rather than paginating by zero.
     */
    protected function perPage(Request $request, int $default = 50, int $max = 200): int
    {
        $requested = $request->query('per_page');

        if ($requested === null || ! is_numeric($requested)) {
            return $default;
        }

        return max(1, min($max, (int) $requested));
    }
}
