<?php

return [
    'shop_name' => env('REPORT_SHOP_NAME', 'J.D. Vegetable'),
    'shop_line' => env('REPORT_SHOP_LINE', 'Stall A-13 · New Market, Noraichcholai'),

    // Who gets the daily business report at day end (comma separated in .env)
    'daily_recipients' => array_values(array_filter(array_map('trim', explode(',', (string) env(
        'DAILY_REPORT_EMAILS',
        'jdvegetablesa13@gmail.com,nethmavilhan2005@gmail.com'
    ))))),

    // Times are shown in the shop's own time (the app itself runs in UTC)
    'timezone' => env('REPORT_TIMEZONE', 'Asia/Colombo'),
];
