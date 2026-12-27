<?php

/** @var \Throwable $exception */

use Atom\Filter\InputFilter;
use Atom\Language\FrameworkText;

?>

<h3><?php echo InputFilter::escapeHtml($exception->getCode()) ?> - <?php echo InputFilter::escapeHtml(FrameworkText::ofException($exception)) ?></h3>
