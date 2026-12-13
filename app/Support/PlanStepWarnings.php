<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Issue;

class PlanStepWarnings
{
    public function __construct(private readonly WriteWarnings $warnings, private readonly TrustedAuthors $trust) {}

    public function child(Issue $child): void
    {
        $parent = $child->parent;
        if (! $parent instanceof Issue || ! $parent->labels()->where('name', 'plan')->where('is_available', true)->exists()) {
            return;
        }

        $body = $this->trust->allows($child->author_login) ? $child->body : null;
        $missing = StepTemplate::missing($body, $child);
        if ($missing !== []) {
            $this->warnings->add('Plan child '.$child->id.' lacks: '.implode(', ', $missing).'.', 'step-contract:'.$child->id);
        }
        $this->plan($parent);
    }

    public function plan(Issue $plan): void
    {
        $count = $plan->children()->where('is_available', true)->count();
        if ($count >= 80) {
            $message = 'Plan "'.$this->trust->title($plan).'" ('.$plan->id.') has '.$count.' children; consider a themed sub-parent.';
            if (GitHubMirror::mirrored() && ! $plan->is_temporary) {
                $message .= ' GitHub allows at most '.(int) config('dibs.child_limit.refuse_above').' sub-tasks.';
            }
            $this->warnings->add($message, 'child-limit:'.$plan->id);
        }
    }
}
