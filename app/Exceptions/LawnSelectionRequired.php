<?php

namespace App\Exceptions;

class LawnSelectionRequired extends EnhancementInputException
{
    public function __construct()
    {
        parent::__construct('Mark the lawn on this photo so the edit stays inside the grass. Your use was returned.');
    }
}
