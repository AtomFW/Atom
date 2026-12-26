<?php

use Atom\Atom;
use Atom\Filter\InputFilter;
use Atom\Form\Form;

?>
<!doctype html>
<html lang="<?php echo InputFilter::escapeHtml(Atom::$app->translator?->locale() ?? 'pl') ?>">

<head>
    <!-- Required meta tags -->
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, shrink-to-fit=no, IE=edge">

    <!-- TSR CSS AND JS -->
    <link rel="stylesheet" href="https://timonix.pl/files/css/timonix_styles_rezult.css">
    <script src="https://code.jquery.com/jquery-3.5.1.slim.min.js" integrity="sha384-DfXdz2htPH0lsSSs5nCTpuj/zy4C+OGpamoFVy38MVBnE+IbbVYUew+OrCXaRkfj" crossorigin="anonymous"></script>
    <script src="https://timonix.pl/files/js/timonix_styles_rezult.js"></script>
    <title><?php echo InputFilter::escapeHtml($this->title) ?></title>
    <?php echo Atom::$app->translator?->headTags() ?>
</head>

<body>
    <header class="">
        <nav class="tsr-nav-menu tsr-p-5px tsr-nav-menu tsr-menu-background">
            <section class="col-ms70 tsr-menu-hiden">
                <section class="col-ms20 tsr-height-100 tsr-height-50px tsr fs-150">
                    <span class="fs-150">Atom</span>
                </section>
                <section class="col-ms80 ">
                    <ol class="menu">
                        <li><a class="nav-link" href="<?php echo Atom::$ROOT_URI ?>/public/">Home</a></li>
                        
                        <li>
                            <a class="nav-link" href="<?php echo Atom::$ROOT_URI ?>/public/contact">Contact</a>
                        </li>
                        
                        <li>
                            <a class="nav-link" href="<?php echo Atom::$ROOT_URI ?>/public/about">About</a>
                        </li>
                        
                        <li>
                            <a class="nav-link" href="<?php echo Atom::$ROOT_URI ?>/public/uploads">upload</a>
                        </li>

                        <li>
                            <a class="nav-link" href="<?php echo Atom::$ROOT_URI ?>/public/uploadsMulti">upload Multi</a>
                        </li>
                        
                        <li>
                            <a class="nav-link" href="<?php echo Atom::$ROOT_URI ?>/public/webPush">web Push</a>
                        </li>
                    </ol>
                </section>
            </section>
            <section class="col-ms30 tsr-width-50-2 tsr-height-40px-3 tsr-float-right-3">
                <?php
                if (Atom::$app->account === null || Atom::$app->account->isGuest) : ?>
                    <ol class="menu">
                         <li class="nav-item active">
                            <a class="nav-link" href="<?php echo Atom::$ROOT_URI ?>/public/login">Login</a>
                        </li>
                        <li class="nav-item active">
                            <a class="nav-link" href="<?php echo Atom::$ROOT_URI ?>/public/register">Register</a>
                        </li>
                    </ol>
                <?php else : ?>
                    <ol class="menu">
                         <li class="nav-item active">
                            <a class="nav-link" href="<?php echo Atom::$ROOT_URI ?>/public/profile">
                                Profile
                            </a>
                        </li>
                        <li class="nav-item active">
                            <?php Form::begin(Atom::$ROOT_URI . '/public/logout', 'post') ?>
                                <button type="submit" class="nav-link">
                                    <?php echo InputFilter::escapeHtml(Atom::$app->user->getDisplayName()) ?> (Logout)
                                </button>
                            <?php Form::end() ?>
                        </li>
                    </ol>
                <?php endif; ?>
            </section>

            <div class="tsr-button-menu-left" onclick="myFunction(this)">
                <div class="bar1"></div>
                <div class="bar2"></div>
                <div class="bar3"></div>
            </div>

            <div class="tsr-button-menu-mobile" onclick="myFunction(this)">
                <div class="bar1"></div>
                <div class="bar2"></div>
                <div class="bar3"></div>
            </div>

            <div class="tsr tsr-display-none tsr-display-block-3 tsr-width-50-3 tsr-width-50px-2 tsr-height-40px tsr-float-right tsr-ma">
                <img src="https://localhost/bm/pliki/logo/logo_bm_black_2_100_100.png" alt="logo" class="tsr">
            </div>

        </nav>
    </header>

    <main class="tsr container">
        <?php if (Atom::$app->session->getFlash('success')) : ?>
            <div class="alert alert-success">
                <p><?php echo InputFilter::escapeHtml(Atom::$app->session->getFlash('success')) ?></p>
            </div>
        <?php endif; ?>
        {{content}}
    </main>

</body>

</html>