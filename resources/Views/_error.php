<?php

/** @var \Throwable $exception */

use Atom\Filter\InputFilter;

?>

<h3><?php echo InputFilter::escapeHtml($exception->getCode()) ?> - <?php echo InputFilter::escapeHtml($exception->getMessage()) ?></h3>
