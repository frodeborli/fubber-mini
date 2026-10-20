<?php

namespace mini\Exceptions;

/**
 * Thrown when a service cannot be provided right now, e.g. because its
 * maxInstances limit is reached and no instance was freed in time.
 */
class ServiceUnavailableException extends ContainerException
{
}
