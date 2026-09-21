<?php

namespace App\Services\Exceptions;

use RuntimeException;

/**
 * The register answered, but not with data: it is throttling us, it is down,
 * or the request timed out. Distinct from "no such company", because the
 * accountant should try again rather than conclude the company is unknown.
 */
class RegistryUnavailable extends RuntimeException {}
