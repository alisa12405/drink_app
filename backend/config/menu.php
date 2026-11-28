<?php

return [
    /*
     * Quy ước giá Size mặc định (theo khuyến nghị SPEC-06 mục 7.1):
     * Giá gốc của món là Size S (+0đ), M (+5.000đ), L (+10.000đ).
     */
    'default_size_options' => [
        'S' => (int) env('MENU_DEFAULT_SIZE_S', 0),
        'M' => (int) env('MENU_DEFAULT_SIZE_M', 5000),
        'L' => (int) env('MENU_DEFAULT_SIZE_L', 10000),
    ],

    'default_size' => 'S',

    'max_toppings_per_item' => 3,
];
