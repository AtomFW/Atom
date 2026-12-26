<!doctype html>
<html lang="<?php echo \Atom\Filter\InputFilter::escapeHtml(\Atom\Atom::$app->translator?->locale() ?? 'pl') ?>">
<head>
    <!-- Required meta tags -->
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, shrink-to-fit=no">

    <!-- TSR CSS AND JS -->
    <link rel="stylesheet" href="https://timonix.pl/files/css/timonix_styles_rezult.css">
    <script src="https://code.jquery.com/jquery-3.5.1.slim.min.js" integrity="sha384-DfXdz2htPH0lsSSs5nCTpuj/zy4C+OGpamoFVy38MVBnE+IbbVYUew+OrCXaRkfj" crossorigin="anonymous"></script>
    <script src="https://timonix.pl/files/js/timonix_styles_rezult.js"></script>
    <title>Welcome to Atom Auth!</title>
    <?php echo \Atom\Atom::$app->translator?->headTags() ?>
</head>
<body>

<div class="container">
    {{content}}
</div>

</body>
</html>