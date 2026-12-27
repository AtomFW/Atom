<?php

declare(strict_types=1);

namespace Atom\Modules\KeyRotation;

/**
 * How far the change of keys has gone. In every stage an application understands those one stage before and after it, so an
 * application that stops answering in the middle does not break the connections of the others.
 */
enum RotationStage: string
{
    case Idle = '';
    /** The new keys are already accepted, but not used yet. */
    case Prepared = 'prepared';
    /** Only in the coordinator: some applications may already use the new keys. */
    case Committing = 'committing';
    /** The new keys are used, the previous ones are still accepted. */
    case Committed = 'committed';
    /** Only in the coordinator: all new keys were tested, so the previous ones are being removed. */
    case Finishing = 'finishing';
    /** Only in the coordinator: the previous keys are being restored. */
    case Reverting = 'reverting';
}
