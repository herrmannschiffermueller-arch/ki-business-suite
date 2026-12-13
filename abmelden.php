<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';

if (istPost()) {
    csrfPruefen();
    Auth::abmelden();
    sitzungStarten();
}
umleiten('anmelden.php');
