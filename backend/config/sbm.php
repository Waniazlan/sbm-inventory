<?php

// Other branches' Inventory apps, as "Name=https://inventory.example;Other branch=https://other.example".
$peers = [];
foreach (array_filter(array_map('trim', explode(';', (string) env('INVENTORY_PEERS', '')))) as $entry) {
    [$name, $url] = array_map('trim', explode('=', $entry, 2) + [1 => '']);
    if ($name !== '' && preg_match('#\Ahttps?://[^\s/?\#]+(/[^\s?\#]*)?\z#', $url)) {
        $peers[] = ['name' => $name, 'url' => rtrim($url, '/')];
    }
}

return [
    'sales_token' => env('INVENTORY_SALES_TOKEN'), 'repair_token' => env('INVENTORY_REPAIR_TOKEN'), 'timezone' => env('SHOP_TIMEZONE', 'Asia/Kuala_Lumpur'),
    // One shared secret for every branch: sent to the peers and required from them.
    'peer_token' => env('INVENTORY_PEER_TOKEN'), 'peers' => $peers,
];
