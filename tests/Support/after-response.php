<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.

/**
 * A web server boots one application per request, so a job queued for after the response runs once. A test process serves
 * many requests with one application, which would run every earlier job again after each of them.
 */
function runAfterResponseJobsOnce(Illuminate\Foundation\Application $app): void
{
    $terminating = new ReflectionProperty(Illuminate\Foundation\Application::class, 'terminatingCallbacks');
    $booted = $terminating->getValue($app);
    Illuminate\Support\Facades\Event::listen(Illuminate\Foundation\Events\Terminating::class, function () use ($app, $terminating, $booted) {
        $jobs = array_slice($terminating->getValue($app), count($booted));
        $terminating->setValue($app, $booted);
        foreach ($jobs as $job) $app->call($job);
    });
}
