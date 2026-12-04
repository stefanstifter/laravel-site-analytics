<?php

declare(strict_types=1);

namespace Stifter\SiteAnalytics\Reports;

use RuntimeException;

/**
 * Carries an exception from building a report through the cache, so it is not taken for a failure of the cache.
 */
final class ReportBuildFailed extends RuntimeException {}
