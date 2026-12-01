<?php

use ConverterStudio\ConverterStudio\Controller\AjaxController;

/**
 * The backend's calls; each one needs access to the Converter Studio module.
 */
return [
    'converterstudio_targets' => [
        'path' => '/converter-studio/targets',
        'methods' => ['GET'],
        'target' => AjaxController::class . '::targetsAction',
        'inheritAccessFromModule' => 'media_converterstudio',
    ],
    'converterstudio_start' => [
        'path' => '/converter-studio/start',
        'methods' => ['POST'],
        'target' => AjaxController::class . '::startAction',
        'inheritAccessFromModule' => 'media_converterstudio',
    ],
    'converterstudio_status' => [
        'path' => '/converter-studio/status',
        'methods' => ['POST'],
        'target' => AjaxController::class . '::statusAction',
        'inheritAccessFromModule' => 'media_converterstudio',
    ],
    'converterstudio_job' => [
        'path' => '/converter-studio/job',
        'methods' => ['POST'],
        'target' => AjaxController::class . '::jobAction',
        'inheritAccessFromModule' => 'media_converterstudio',
    ],
];
