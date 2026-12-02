<?php

arch('no debugging calls are left in the code')
    ->expect(['dd', 'dump', 'ddd', 'ray', 'var_dump', 'print_r', 'die', 'exit'])
    ->not->toBeUsed();

arch('application code does not depend on tests')
    ->expect('App')
    ->not->toUse('Tests');
