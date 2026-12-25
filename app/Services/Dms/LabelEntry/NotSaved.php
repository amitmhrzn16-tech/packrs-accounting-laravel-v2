<?php

namespace App\Services\Dms\LabelEntry;

use RuntimeException;

/** The DMS turned a parcel down. Nothing was saved, and a person looks at it. */
final class NotSaved extends RuntimeException {}
