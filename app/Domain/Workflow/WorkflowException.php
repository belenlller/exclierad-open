<?php

namespace App\Domain\Workflow;

/** Paso del flujo de sala que no procede; el mensaje se muestra tal cual a quien lo intentó. */
class WorkflowException extends \DomainException {}
