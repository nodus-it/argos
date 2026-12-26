<?php

declare(strict_types=1);

namespace App\Enums;

use App\Models\Task;

/** What a system that handed a task over is told (part of the public API, see docs/REST-API.md). */
enum TaskCallbackStatus: string
{
    case Working = 'working';
    /** Someone has to answer, approve or take over. */
    case Waiting = 'waiting';
    /** The work is ready; with a pull request when the task ships one. */
    case Finished = 'finished';
    case Failed = 'failed';
    /** Merged or marked as done. */
    case Closed = 'closed';
    case Cancelled = 'cancelled';

    public static function of(Task $task): self
    {
        return match ($task->state()) {
            TaskState::Preparing, TaskState::Running => self::Working,
            TaskState::Waiting => self::Waiting,
            TaskState::Failed => self::Failed,
            TaskState::Done => self::Closed,
            TaskState::Cancelled => self::Cancelled,
            TaskState::Archived => $task->status === TaskStatus::Cancelled ? self::Cancelled : self::Closed,
            TaskState::PrOpen, TaskState::Ready => match ($task->auto_state) {
                AutoTaskState::Failed => self::Failed,
                AutoTaskState::Paused, AutoTaskState::BudgetExceeded => self::Waiting,
                AutoTaskState::Done => self::Finished,
                default => $task->status === TaskStatus::PrOpen ? self::Finished : self::Waiting,
            },
        };
    }
}
