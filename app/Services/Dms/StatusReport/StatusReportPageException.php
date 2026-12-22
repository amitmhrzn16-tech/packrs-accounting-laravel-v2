<?php

namespace App\Services\Dms\StatusReport;

use RuntimeException;

/** One DMS page that could not be read, where the rest of the report still can be. */
class StatusReportPageException extends RuntimeException {}
