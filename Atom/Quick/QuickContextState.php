<?php

declare(strict_types=1);

namespace Atom\Quick;

/**
 * Part of an HTML document that `QuickContext` is reading.
 */
enum QuickContextState
{
    case Text;
    /** Content of `<script>`, `<style>`, `<title>` or `<textarea>`. */
    case Raw;
    case Comment;
    /** Inside a tag, between attributes. */
    case Tag;
    case AttributeName;
    /** After `=`. */
    case BeforeValue;
    case Value;
}
