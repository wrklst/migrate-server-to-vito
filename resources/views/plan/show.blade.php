@use('App\Enums\StepStatus')
@use('App\Enums\StepType')
@use('App\Services\TransferScript')

<x-layouts.app title="Plan">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <h1 class="text-2xl font-semibold tracking-tight">Migration plan</h1>
            <p class="mt-1 text-sm text-stone-600">
                {{ $plan->strategy->label() }} · {{ $plan->vito_project_name ? "Vito project {$plan->vito_project_name}" : 'no Vito project chosen' }} · {{ $finishedStepCount }} of {{ $stepCount }} steps done.
                Steps within a block run top to bottom; blocks of different sites can be worked on side by side.
            </p>
        </div>

        <form method="POST" action="{{ route('plan.destroy') }}">
            @csrf
            @method('DELETE')
            <x-button variant="ghost" onclick="return confirm('Discard this plan and its progress? Servers and sites are not touched.')">Discard plan</x-button>
        </form>
    </div>

    <div class="mt-4 h-1.5 overflow-hidden rounded-full bg-stone-200" role="progressbar" aria-label="Plan progress" aria-valuemin="0" aria-valuemax="{{ $stepCount }}" aria-valuenow="{{ $finishedStepCount }}">
        <div class="h-full rounded-full bg-emerald-500" style="width: {{ $stepCount ? $finishedStepCount / $stepCount * 100 : 0 }}%"></div>
    </div>

    @php $firstOpenGroup = $rounds->flatten(1)->first(fn ($group) => $group->contains(fn ($step) => ! $step->status->isFinished()))?->first()->group_key; @endphp

    <div class="mt-8 space-y-10">
        @foreach ($rounds as $number => $groups)
            @php $roundSteps = $groups->flatten(1); @endphp
            @php $roundDone = $roundSteps->filter(fn ($step) => $step->status->isFinished())->count(); @endphp

            <section aria-labelledby="round-{{ $number }}">
                <div class="flex items-baseline gap-3">
                    <h2 id="round-{{ $number }}" class="text-lg font-semibold tracking-tight">
                        <span class="text-stone-400">{{ $number }}.</span> {{ $roundSteps->first()->round_title }}
                    </h2>
                    <span class="text-sm text-stone-500 tabular-nums">{{ $roundDone }}/{{ $roundSteps->count() }}</span>
                </div>

                <div class="mt-3 space-y-2">
                    @foreach ($groups as $key => $steps)
                        @php $done = $steps->filter(fn ($step) => $step->status->isFinished())->count(); @endphp
                        @php $hasFailure = $steps->contains(fn ($step) => $step->status === StepStatus::Failed); @endphp
                        @php $isRecycle = $steps->first()->site_id === null; @endphp

                        @php $isOpen = $key === $firstOpenGroup || $hasFailure || $steps->contains(fn ($step) => $errors->has("confirmation_{$step->id}")); @endphp

                        <div class="rounded-xl border border-stone-200 bg-white" data-group>
                            <button type="button" data-group-toggle aria-expanded="{{ $isOpen ? 'true' : 'false' }}" aria-controls="group-{{ $key }}" class="group flex w-full flex-wrap items-center gap-x-3 gap-y-1 rounded-xl px-4 py-3 text-left hover:bg-stone-50">
                                <svg class="size-4 shrink-0 text-stone-400 group-aria-expanded:rotate-90" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M7.2 14.8a.75.75 0 0 1 0-1.06L10.94 10 7.2 6.26a.75.75 0 1 1 1.06-1.06l4.27 4.27a.75.75 0 0 1 0 1.06l-4.27 4.27a.75.75 0 0 1-1.06 0Z" clip-rule="evenodd" /></svg>
                                <span class="min-w-0 flex-1 text-sm font-medium">{{ $steps->first()->group_title }}</span>
                                @if ($isRecycle)
                                    <x-badge color="amber">Server</x-badge>
                                @endif
                                @if ($hasFailure)
                                    <x-badge color="red">Failed</x-badge>
                                @elseif ($done === $steps->count())
                                    <x-badge color="emerald">Done</x-badge>
                                @else
                                    <span class="text-xs text-stone-500 tabular-nums">{{ $done }}/{{ $steps->count() }}</span>
                                @endif
                            </button>

                            <ol id="group-{{ $key }}" class="divide-y divide-stone-100 border-t border-stone-100" @if (! $isOpen) hidden @endif>
                                @foreach ($steps as $step)
                                    @php $phrase = $step->confirmationPhrase(); @endphp

                                    <li id="step-{{ $step->id }}" class="px-4 py-3 target:bg-amber-50/60">
                                        <div class="flex flex-wrap items-start gap-x-3 gap-y-2">
                                            <span @class([
                                                'mt-0.5 grid size-5 shrink-0 place-items-center rounded-full text-[11px] font-semibold',
                                                'bg-emerald-500 text-white' => $step->status === StepStatus::Done,
                                                'bg-red-500 text-white' => $step->status === StepStatus::Failed,
                                                'bg-sky-500 text-white' => $step->status === StepStatus::Waiting,
                                                'bg-stone-900 text-white' => $step->status === StepStatus::Pending && $step->is_actionable,
                                                'bg-stone-100 text-stone-500' => in_array($step->status, [StepStatus::Pending, StepStatus::Skipped]) && ! $step->is_actionable,
                                            ]) aria-hidden="true">{{ $step->status === StepStatus::Done ? '✓' : ($step->status === StepStatus::Failed ? '!' : $loop->iteration) }}</span>

                                            <div class="min-w-0 flex-1">
                                                <p @class(['text-sm', 'font-medium' => $step->is_actionable, 'text-stone-500' => ! $step->is_actionable])>
                                                    {{ $step->type->label() }}
                                                    <span class="sr-only">· {{ $step->status->label() }}</span>
                                                </p>
                                                <p class="mt-0.5 text-xs text-stone-500">
                                                    @if ($step->type->isManual())
                                                        By hand
                                                    @else
                                                        Automatic · {{ in_array($step->type, [StepType::SwitchDns, StepType::VerifyEmpty]) ? 'DNS' : ($step->type->provider() ?? \App\Enums\Provider::from(in_array($step->type, [StepType::RemoveOldSite, StepType::RemoveFromPanel]) ? $step->source_panel->value : $step->target_panel->value))->label() }} API
                                                    @endif
                                                    @if ($step->completed_at) · finished {{ $step->completed_at->diffForHumans() }} @endif
                                                </p>
                                            </div>

                                            <div class="flex flex-wrap items-center gap-2">
                                                @if ($step->is_actionable)
                                                    @unless ($step->type->isManual())
                                                        <form id="run-{{ $step->id }}" method="POST" action="{{ route('steps.run', $step) }}" class="flex flex-wrap items-center gap-2">
                                                            @csrf
                                                            @if ($phrase)
                                                                <label class="sr-only" for="confirmation-{{ $step->id }}">Type {{ $phrase }} to confirm</label>
                                                                <input id="confirmation-{{ $step->id }}" name="confirmation" autocomplete="off" placeholder="Type {{ $phrase }}" class="w-48 rounded-md border border-stone-300 bg-white px-2.5 py-1.5 font-mono text-xs focus:border-red-600 focus:outline-2 focus:-outline-offset-1 focus:outline-red-600">
                                                            @endif
                                                            <x-button :variant="$phrase ? 'danger' : 'primary'">
                                                                {{ $step->status === StepStatus::Waiting ? 'Check again' : ($step->status === StepStatus::Failed ? 'Retry' : 'Run') }}
                                                            </x-button>
                                                        </form>
                                                    @endunless

                                                    <form method="POST" action="{{ route('steps.complete', $step) }}">
                                                        @csrf
                                                        <x-button :variant="$step->type->isManual() ? 'primary' : 'ghost'" :onclick="$step->type->isManual() ? null : 'return confirm(\'Mark this step as done without running it?\')'">Mark as done</x-button>
                                                    </form>
                                                @elseif ($step->status->isFinished())
                                                    <form method="POST" action="{{ route('steps.reopen', $step) }}">
                                                        @csrf
                                                        <x-button variant="ghost">Reopen</x-button>
                                                    </form>
                                                @endif
                                            </div>
                                        </div>

                                        @if ($step->is_actionable && $step->type === StepType::AddToVito)
                                            <div class="mt-2 ml-8 max-w-xl">
                                                <label for="services-{{ $step->id }}" class="block text-xs font-medium text-stone-700">Services Vito installs on {{ $step->targetServer->name }}</label>
                                                <textarea id="services-{{ $step->id }}" name="services" form="run-{{ $step->id }}" rows="7" spellcheck="false" class="mt-1 block w-full rounded-md border border-stone-300 bg-white px-3 py-2 font-mono text-xs focus:border-stone-900 focus:outline-2 focus:-outline-offset-1 focus:outline-stone-900">{{ $step->metaValue('services', \App\Services\VitoServices::toText(\App\Services\VitoServices::for($step->targetServer))) }}</textarea>
                                                <p class="mt-1 text-xs text-stone-500">
                                                    Derived from what this server ran before ({{ $step->targetServer->database_server ?: 'database unknown' }}{{ $step->targetServer->has_redis ? ', Redis' : '' }}) and the PHP versions of the sites that move onto it.
                                                    One per line as type:name:version; change it before running if needed.
                                                </p>
                                            </div>
                                        @endif

                                        @error("confirmation_{$step->id}")
                                            <p class="mt-2 ml-8 text-sm text-red-700" role="alert">{{ $message }}</p>
                                        @enderror

                                        @if ($phrase && $step->is_actionable)
                                            <p class="mt-2 ml-8 text-xs text-red-700">
                                                @switch($step->type)
                                                    @case(StepType::RebuildServer)
                                                        Wipes every byte on {{ $step->targetServer->name }} ({{ $step->targetServer->ip_address }}). This cannot be undone.
                                                        @break
                                                    @case(StepType::RemoveFromPanel)
                                                        {{ $step->source_panel === \App\Enums\Panel::Forge ? 'Archives' : 'Removes' }} {{ $step->targetServer->name }} in {{ $step->source_panel->label() }}. The machine at Hetzner is kept.
                                                        @break
                                                    @case(StepType::TakeOffline)
                                                        Puts every WordPress site on {{ $step->targetServer->name }} into maintenance mode: visitors see "briefly unavailable" until the site is restored on Vito.
                                                        @break
                                                    @case(StepType::RemoveVolume)
                                                        Deletes the Hetzner volume with the copy of {{ $step->targetServer->name }}. Only when every site was checked on the new server.
                                                        @break
                                                    @case(StepType::RemoveOldSite)
                                                        Deletes the files and database of {{ $step->site?->domain }} on {{ $step->sourceServer?->name }}.
                                                        @break
                                                @endswitch
                                            </p>
                                        @endif

                                        @if ($step->output)
                                            <pre @class([
                                                'mt-2 ml-8 overflow-x-auto rounded-md px-3 py-2 text-xs whitespace-pre-wrap',
                                                'bg-red-50 text-red-900' => $step->status === StepStatus::Failed,
                                                'bg-stone-50 text-stone-700' => $step->status !== StepStatus::Failed,
                                            ])>{{ $step->output }}</pre>
                                        @endif

                                        @if ($step->is_actionable && $step->type->isManual())
                                            @php
                                                $script = match ($step->type) {
                                                    StepType::MoveInPanel => "SpinupWP → {$step->sourceServer->name} → {$step->site->domain} → Move Site → {$step->targetServer->name}",
                                                    StepType::CopyData => TransferScript::copy($step),
                                                    StepType::VerifySite => TransferScript::verify($step),
                                                    StepType::BackupConfig => \App\Services\ConfigBackup::script($step->targetServer),
                                                };
                                                $rootPassword = $step->type === StepType::AuthorizeKey ? $step->sibling(StepType::RebuildServer)?->metaValue('root_password') : null;
                                            @endphp

                                            <div class="mt-2 ml-8">
                                                @if ($step->type === StepType::MoveInPanel)
                                                    <p class="mb-2 text-xs text-stone-600">SpinupWP has no API for this. Start "Move Site" in the dashboard; it copies files, database, Nginx config, cron entries and the certificate. Mark this step as done once SpinupWP finished; the next step checks the result.</p>
                                                @elseif ($step->type === StepType::CopyData)
                                                    <p class="mb-2 text-xs text-stone-600">Run this from your machine. Review it first: paths follow the panel defaults, and the database password of the new site is filled in once the site was created from here.</p>
                                                @elseif ($step->type === StepType::BackupConfig)
                                                    <p class="mb-2 text-xs text-stone-600">
                                                        Saves the Nginx, PHP, MySQL and Redis configuration, the settings in effect, cron tables and the configuration files of every site to this machine.
                                                        Do it early: the files are what you compare against when a site with custom settings is set up in Vito. The server cannot be detached or rebuilt without it.
                                                    </p>
                                                @elseif ($step->type === StepType::VerifySite)
                                                    <p class="mb-2 text-xs text-stone-600">Check the copy before DNS is switched. HTTPS only works after the DNS switch, when the certificate can be issued.</p>
                                                @elseif ($rootPassword)
                                                    <p class="mb-2 text-xs text-stone-600">Root password from Hetzner: <code class="rounded bg-stone-100 px-1 py-0.5 font-mono select-all">{{ $rootPassword }}</code></p>
                                                @endif

                                                <div class="relative">
                                                    <pre class="overflow-x-auto rounded-md bg-stone-900 px-3 py-2.5 pr-16 font-mono text-xs leading-relaxed text-stone-100" tabindex="0"><code>{{ $script }}</code></pre>
                                                    <button type="button" data-copy class="absolute top-2 right-2 rounded bg-white/10 px-2 py-1 text-xs font-medium text-white hover:bg-white/20">Copy</button>
                                                </div>
                                            </div>
                                        @endif
                                    </li>
                                @endforeach
                            </ol>
                        </div>
                    @endforeach
                </div>
            </section>
        @endforeach
    </div>
</x-layouts.app>
