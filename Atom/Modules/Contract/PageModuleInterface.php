<?php

declare(strict_types=1);

namespace Atom\Modules\Contract;

use Atom\Atom;

/**
 * Module that prepares something for HTML pages, such as smaller CSS files or data for search engines.
 */
interface PageModuleInterface
{
    /**
     * Called while the application starts, before the tags of `<head>` are made. The database, the session, the cache and the
     * paths are ready; permissions, views and `boot()` of modules come later. Not called for data only (ATPI, LiveData).
     */
    public function preparePage(Atom $app): void;
}
