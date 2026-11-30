<?php

return [
    // Set this only after registering a reviewed Dragon Fortune math adapter.
    'dragon_fortune_engine_version' => env('DRAGON_FORTUNE_MATH_ENGINE_VERSION', 'unbound'),
    'dragon_fortune_simulation_spins' => (int) env('DRAGON_FORTUNE_SIMULATION_SPINS', 100000000),
];
