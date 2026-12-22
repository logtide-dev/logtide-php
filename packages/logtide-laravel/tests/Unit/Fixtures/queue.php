<?php

// stand-ins for what illuminate/queue and the application provide; only for a process of its own

namespace Illuminate\Queue\Events {
    class JobProcessing
    {
        public function __construct(public string $connectionName, public object $job)
        {
        }
    }

    class JobProcessed extends JobProcessing
    {
    }

    class JobExceptionOccurred extends JobProcessing
    {
    }

    class JobFailed extends JobProcessing
    {
    }

    class Looping
    {
    }

    class WorkerStopping
    {
    }
}

namespace LogTide\Laravel\Integration {
    function config(string $key, mixed $default = null): mixed
    {
        return $default;
    }
}
