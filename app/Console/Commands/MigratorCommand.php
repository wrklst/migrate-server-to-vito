<?php

namespace App\Console\Commands;

use App\Enums\StepType;
use App\Models\MigrationPlan;
use App\Models\MigrationStep;
use App\Models\Server;
use App\Models\Site;
use App\Services\ConfigBackup;
use App\Services\TransferScript;
use App\Services\VitoServices;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * Base of the migrator:* commands. They do what the web interface does and always answer in JSON,
 * so the tool can be driven from a terminal or by an agent.
 */
abstract class MigratorCommand extends Command
{
    /**
     * Run the command and report failures as JSON instead of a stack trace.
     */
    public function handle(): int
    {
        try {
            return $this->respond($this->run_());
        } catch (InvalidArgumentException $exception) {
            $this->line(json_encode(['error' => $exception->getMessage()], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

            return self::FAILURE;
        }
    }

    /**
     * @return array<string, mixed>
     */
    abstract protected function run_(): array;

    /**
     * @param  array<string, mixed>  $data
     */
    private function respond(array $data): int
    {
        $this->line(json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        return isset($data['error']) ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Find a server by its name, IP address or ID.
     */
    protected function server(string $reference): Server
    {
        return Server::query()->where('name', $reference)->orWhere('ip_address', $reference)->orWhere('id', $reference)->first()
            ?? throw new InvalidArgumentException("No server \"{$reference}\". Known servers: ".Server::query()->orderBy('name')->pluck('name')->implode(', '));
    }

    protected function site(string $domain): Site
    {
        return Site::query()->where('domain', strtolower($domain))->first()
            ?? throw new InvalidArgumentException("No site \"{$domain}\".");
    }

    protected function plan(): MigrationPlan
    {
        return MigrationPlan::query()->latest('id')->first()
            ?? throw new InvalidArgumentException('There is no plan. Create one with migrator:plan:create.');
    }

    protected function step(string|int $id): MigrationStep
    {
        return MigrationStep::query()->with(['site', 'sourceServer', 'targetServer'])->find($id)
            ?? throw new InvalidArgumentException("No step #{$id}. List the steps with migrator:plan.");
    }

    /**
     * @return array<string, mixed>
     */
    protected function describeStep(MigrationStep $step, bool $withCommands = false): array
    {
        $blockedBy = $step->status->isFinished() ? null : $step->blockedBy();

        $data = [
            'id' => $step->id,
            'type' => $step->type->value,
            'label' => $step->type->label(),
            'status' => $step->status->value,
            'actionable' => ! $step->status->isFinished() && $blockedBy === null,
            'how' => $step->type->isManual() ? 'by hand: run the commands, then migrator:step:done' : 'automatic: migrator:step:run',
            'confirm' => $step->confirmationPhrase(),
            'site' => $step->site?->domain,
            'from' => $step->sourceServer?->name,
            'server' => $step->targetServer?->name,
            'waits_for' => $blockedBy ? "#{$blockedBy->id} {$blockedBy->type->label()}" : null,
            'output' => $step->output,
        ];

        if ($withCommands) {
            $data['commands'] = match ($step->type) {
                StepType::MoveInPanel => "In SpinupWP: {$step->sourceServer->name} → {$step->site->domain} → Move Site → {$step->targetServer->name}",
                StepType::CopyData => TransferScript::copy($step),
                StepType::VerifySite => TransferScript::verify($step),
                StepType::BackupConfig => ConfigBackup::script($step->targetServer),
                StepType::SetupBackups => TransferScript::backups($step->targetServer),
                default => null,
            };

            if ($step->type === StepType::AddToVito) {
                $data['services'] = $step->metaValue('services', VitoServices::toText(VitoServices::for($step->targetServer)));
            }

            if ($step->type === StepType::AuthorizeKey) {
                $data['root_password'] = $step->sibling(StepType::RebuildServer)?->metaValue('root_password');
            }
        }

        return array_filter($data, fn (mixed $value) => $value !== null);
    }
}
