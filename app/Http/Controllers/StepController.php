<?php

namespace App\Http\Controllers;

use App\Enums\StepStatus;
use App\Models\MigrationStep;
use App\Services\StepRunner;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class StepController extends Controller
{
    public function run(Request $request, MigrationStep $step, StepRunner $runner): RedirectResponse
    {
        $this->confirm($request, $step);

        return $this->backTo($runner->run($step, $request->only('services')));
    }

    public function complete(Request $request, MigrationStep $step, StepRunner $runner): RedirectResponse
    {
        return $this->backTo($runner->complete($step));
    }

    public function reopen(MigrationStep $step): RedirectResponse
    {
        $step->fill(['status' => StepStatus::Pending, 'completed_at' => null])->save();

        return $this->backTo($step);
    }

    /**
     * Destructive steps only run after the name of what they destroy was typed in.
     */
    private function confirm(Request $request, MigrationStep $step): void
    {
        $phrase = $step->confirmationPhrase();

        if ($phrase !== null && trim((string) $request->input('confirmation')) !== $phrase) {
            throw ValidationException::withMessages([
                "confirmation_{$step->id}" => "Type \"{$phrase}\" to confirm.",
            ])->redirectTo(route('plan.show').'#step-'.$step->id);
        }
    }

    private function backTo(MigrationStep $step): RedirectResponse
    {
        return redirect()->to(route('plan.show').'#step-'.$step->id);
    }
}
