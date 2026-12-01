<?php
declare(strict_types=1);

$query = [];
foreach (['branch', 'q'] as $parameter) {
    if (isset($_GET[$parameter]) && is_string($_GET[$parameter])) {
        $query[$parameter] = $_GET[$parameter];
    }
}

$target = 'bad_inventory_list.php';
if ($query !== []) {
    $target .= '?' . http_build_query($query);
}

header('Location: ' . $target, true, 302);
exit;
