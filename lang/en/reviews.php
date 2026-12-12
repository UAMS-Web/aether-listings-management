<?php

declare(strict_types=1);

// The reply guardrail's wording is owned by compliance: change it only with their approval.
return [
    'warning' => 'A reply is public. It must not confirm that the reviewer is or was a patient, or disclose any health information, even if the review does.',
    'checklist' => [
        'no_patient' => 'This reply does not confirm that the reviewer is or was a patient.',
        'no_health_information' => 'This reply discloses no health information.',
    ],
];
