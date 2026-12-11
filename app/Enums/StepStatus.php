<?php

namespace App\Enums;

enum StepStatus: string
{
    case Pending = 'pending';
    case Waiting = 'waiting';
    case Done = 'done';
    case Failed = 'failed';
    case Skipped = 'skipped';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'To do',
            self::Waiting => 'In progress',
            self::Done => 'Done',
            self::Failed => 'Failed',
            self::Skipped => 'Skipped',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Pending => 'zinc',
            self::Waiting => 'sky',
            self::Done => 'emerald',
            self::Failed => 'red',
            self::Skipped => 'zinc',
        };
    }

    public function isFinished(): bool
    {
        return $this === self::Done || $this === self::Skipped;
    }
}
