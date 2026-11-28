<?php

namespace App\Enums;

enum GenerationSubmissionState: string
{
    case Pending = 'pending';
    case Accepted = 'accepted';
    case Rejected = 'rejected';
    case OutcomeUnknown = 'outcome_unknown';
}
