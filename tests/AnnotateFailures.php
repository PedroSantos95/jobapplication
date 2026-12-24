<?php

namespace Tests;

use PHPUnit\Event\Code\Test;
use PHPUnit\Event\Code\TestMethod;
use PHPUnit\Event\Test\Errored;
use PHPUnit\Event\Test\ErroredSubscriber;
use PHPUnit\Event\Test\Failed;
use PHPUnit\Event\Test\FailedSubscriber;
use PHPUnit\Runner\Extension\Extension;
use PHPUnit\Runner\Extension\Facade;
use PHPUnit\Runner\Extension\ParameterCollection;
use PHPUnit\TextUI\Configuration\Configuration;

/**
 * In GitHub Actions, names the tests that failed in annotations, which can be
 * read without the log. Only names: the messages of a failure and the data of a
 * test may have values.
 */
final class AnnotateFailures implements Extension
{
    public function bootstrap(Configuration $configuration, Facade $facade, ParameterCollection $parameters): void
    {
        if (getenv('GITHUB_ACTIONS') !== 'true') {
            return;
        }

        $facade->registerSubscribers(
            new class implements FailedSubscriber
            {
                public function notify(Failed $event): void
                {
                    AnnotateFailures::annotate($event->test());
                }
            },
            new class implements ErroredSubscriber
            {
                public function notify(Errored $event): void
                {
                    AnnotateFailures::annotate($event->test());
                }
            },
        );
    }

    public static function annotate(Test $test): void
    {
        $name = $test instanceof TestMethod ? $test->className().'::'.$test->methodName() : basename($test->file());

        fwrite(STDERR, "\n::error::Test failed: {$name}\n");
    }
}
