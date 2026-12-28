<?php

namespace App\Support;

use RuntimeException;

/**
 * The user cancelled the download a job is working on (see Cancellation). Code
 * that turns a failure into something else lets this one through.
 */
class DownloadCancelledException extends RuntimeException {}
