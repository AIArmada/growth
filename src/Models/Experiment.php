<?php

declare(strict_types=1);

namespace AIArmada\Growth\Models;

use AIArmada\CommerceSupport\Concerns\HasCommerceAudit;
use AIArmada\CommerceSupport\Concerns\LogsCommerceActivity;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScope;
use AIArmada\CommerceSupport\Support\OwnerScopeKey;
use AIArmada\CommerceSupport\Support\OwnerTuple\OwnerTupleColumns;
use AIArmada\CommerceSupport\Traits\HasOwner;
use AIArmada\CommerceSupport\Traits\HasOwnerScopeConfig;
use AIArmada\CommerceSupport\Traits\HasOwnerScopeKey;
use AIArmada\Growth\Actions\DeleteExperimentDependents;
use AIArmada\Growth\Actions\ResolveExperimentPreset;
use AIArmada\Growth\Enums\ExperimentModuleType;
use AIArmada\Growth\Enums\ExperimentStatus;
use AIArmada\Growth\Queries\ScopeSignalQueryToOwner;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;
use InvalidArgumentException;
use OwenIt\Auditing\Contracts\Audit;
use OwenIt\Auditing\Contracts\Auditable;
use RuntimeException;

/**
 * @property string $id
 * @property string $tracked_property_id
 * @property string|null $owner_type
 * @property string|null $owner_id
 * @property string $owner_scope
 * @property string $name
 * @property string $slug
 * @property string|null $description
 * @property string $module_type
 * @property ExperimentStatus $status
 * @property string $goal_event_name
 * @property string $goal_event_category
 * @property string $winner_metric
 * @property array<string, mixed>|null $audience
 * @property array<string, mixed>|null $settings
 * @property CarbonImmutable|null $started_at
 * @property CarbonImmutable|null $ended_at
 * @property CarbonImmutable|null $paused_at
 * @property CarbonImmutable|null $concluded_at
 * @property CarbonImmutable|null $archived_at
 * @property-read TrackedProperty $trackedProperty
 * @property-read Collection<int, Variant> $variants
 * @property-read Collection<int, Assignment> $assignments
 */
final class Experiment extends Model implements Auditable
{
    use HasCommerceAudit {
        transitionTo as private transitionToAudit;
    }
    use HasFactory;
    use HasOwner;
    use HasOwnerScopeConfig;
    use HasOwnerScopeKey {
        resolveOwnerScopeKey as private resolveBaseOwnerScopeKey;
    }
    use HasUuids;
    use LogsCommerceActivity;

    protected static string $ownerScopeConfigKey = 'growth.owner';

    /** @var list<string> */
    protected $hidden = [
        'owner_scope',
    ];

    /** @var list<string> */
    protected $fillable = [
        'tracked_property_id',
        'name',
        'slug',
        'description',
        'module_type',
        'status',
        'goal_event_name',
        'goal_event_category',
        'winner_metric',
        'audience',
        'settings',
        'started_at',
        'ended_at',
        'paused_at',
        'concluded_at',
        'archived_at',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'status' => ExperimentStatus::class,
        'audience' => 'array',
        'settings' => 'array',
        'started_at' => 'immutable_datetime',
        'ended_at' => 'immutable_datetime',
        'paused_at' => 'immutable_datetime',
        'concluded_at' => 'immutable_datetime',
        'archived_at' => 'immutable_datetime',
    ];

    public function getTable(): string
    {
        $tables = config('growth.database.tables', []);
        $prefix = config('growth.database.table_prefix', 'growth_');

        return $tables['experiments'] ?? $prefix . 'experiments';
    }

    /**
     * @return BelongsTo<TrackedProperty, $this>
     */
    public function trackedProperty(): BelongsTo
    {
        return $this->belongsTo(TrackedProperty::class, 'tracked_property_id');
    }

    /**
     * @return HasMany<Variant, $this>
     */
    public function variants(): HasMany
    {
        return $this->hasMany(Variant::class, 'experiment_id');
    }

    /**
     * @return HasMany<Assignment, $this>
     */
    public function assignments(): HasMany
    {
        return $this->hasMany(Assignment::class, 'experiment_id');
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', ExperimentStatus::Active->value);
    }

    /**
     * @throws InvalidArgumentException when a terminal experiment would be reopened.
     */
    public function transitionTo(ExperimentStatus | Audit $status, bool | string | null $notes = null): static
    {
        if ($status instanceof Audit) {
            $this->transitionToAudit($status, is_bool($notes) ? $notes : false);

            return $this;
        }

        if ($this->exists) {
            $currentStatus = $this->getAttribute('status');

            if (! $currentStatus instanceof ExperimentStatus) {
                throw new InvalidArgumentException('Experiment status must be resolved before transitioning.');
            }

            if ($currentStatus === $status) {
                unset($notes);

                return $this;
            }

            $allowed = match ($currentStatus) {
                ExperimentStatus::Archived => [],
                ExperimentStatus::Concluded => [ExperimentStatus::Archived],
                default => [
                    ExperimentStatus::Draft,
                    ExperimentStatus::Active,
                    ExperimentStatus::Paused,
                    ExperimentStatus::Concluded,
                    ExperimentStatus::Archived,
                ],
            };

            if (! in_array($status, $allowed, true)) {
                throw new InvalidArgumentException('A concluded or archived experiment cannot be reopened.');
            }
        }

        $at = CarbonImmutable::now();

        $this->status = $status;

        match ($status) {
            ExperimentStatus::Draft => $this->paused_at = null,
            ExperimentStatus::Active => $this->transitionToActive($at),
            ExperimentStatus::Paused => $this->transitionToPaused($at),
            ExperimentStatus::Concluded => $this->transitionToConcluded($at),
            ExperimentStatus::Archived => $this->transitionToArchived($at),
        };

        unset($notes);

        return $this;
    }

    /**
     * Count variants and assignments whose owner tuple matches the experiment.
     *
     * Eloquent owner scopes do not apply inside correlated subqueries, so the
     * child query is deliberately unscoped before the explicit tuple match.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeWithOwnerMatchedCounts(Builder $query): Builder
    {
        $experimentTable = $query->getModel()->getTable();

        if ($query->getQuery()->columns === null) {
            $query->select($experimentTable . '.*');
        }

        return $query
            ->selectSub($this->ownerMatchedChildCount(Variant::class, $experimentTable), 'variants_count')
            ->selectSub($this->ownerMatchedChildCount(Assignment::class, $experimentTable), 'assignments_count');
    }

    protected static function booted(): void
    {
        static::creating(function (Experiment $experiment): void {
            $slug = $experiment->getAttribute('slug');

            if (! is_string($slug) || $slug === '') {
                $experiment->slug = Str::slug($experiment->name);
            }

            $moduleType = $experiment->getAttribute('module_type');

            if (! is_string($moduleType) || $moduleType === '') {
                $experiment->module_type = (string) config('growth.defaults.module_type', 'ab_test');
            }

            $preset = null;

            if (config('growth.features.preset_modules.enabled', true)) {
                $supportedModuleType = ExperimentModuleType::tryFrom($experiment->module_type);

                if ($supportedModuleType instanceof ExperimentModuleType) {
                    $preset = app(ResolveExperimentPreset::class)->handle($supportedModuleType->value);
                    $experiment->module_type = $supportedModuleType->value;
                }
            }

            $goalEventName = $experiment->getAttribute('goal_event_name');

            if (! is_string($goalEventName) || $goalEventName === '') {
                $experiment->goal_event_name = is_array($preset)
                    ? (string) $preset['goal_event_name']
                    : (string) config('growth.integrations.signals.purchase_event_name', 'order.paid');
            }

            $goalEventCategory = $experiment->getAttribute('goal_event_category');

            if (! is_string($goalEventCategory) || $goalEventCategory === '') {
                $experiment->goal_event_category = is_array($preset)
                    ? (string) $preset['goal_event_category']
                    : 'conversion';
            }

            $winnerMetric = $experiment->getAttribute('winner_metric');

            if (! is_string($winnerMetric) || $winnerMetric === '') {
                $experiment->winner_metric = is_array($preset)
                    ? (string) $preset['winner_metric']
                    : (string) config('growth.defaults.winner_metric', 'revenue_per_visitor');
            }

            static::applyPresetSettings($experiment, $preset);
        });

        static::saving(function (Experiment $experiment): void {
            static::applySupportedPresetSettings($experiment);

            $trackedPropertyId = $experiment->getAttribute('tracked_property_id');

            if ($trackedPropertyId === '' || $trackedPropertyId === null) {
                throw new RuntimeException('tracked_property_id is required for a growth experiment.');
            }

            if ($experiment->exists && $experiment->isDirty('tracked_property_id')) {
                throw new InvalidArgumentException('Growth experiment tracked_property_id cannot be changed after creation.');
            }

            if (! static::trackedPropertyExists($experiment)) {
                $message = static::resolveOwnerScopeConfig()->enabled || TrackedProperty::ownerScopeConfig()->enabled
                    ? 'Invalid tracked_property_id: does not belong to the current owner scope.'
                    : 'Invalid tracked_property_id: tracked property does not exist.';

                throw new RuntimeException($message);
            }
        });

        static::deleting(function (Experiment $experiment): void {
            app(DeleteExperimentDependents::class)->handle($experiment);
        });
    }

    private function transitionToActive(CarbonImmutable $at): void
    {
        $this->started_at ??= $at;
        $this->paused_at = null;
    }

    private function transitionToPaused(CarbonImmutable $at): void
    {
        $this->paused_at ??= $at;
    }

    private function transitionToConcluded(CarbonImmutable $at): void
    {
        $this->concluded_at ??= $at;
        $this->ended_at ??= $at;
        $this->paused_at = null;
    }

    private function transitionToArchived(CarbonImmutable $at): void
    {
        $this->archived_at ??= $at;
        $this->ended_at ??= $at;
        $this->paused_at = null;
    }

    /**
     * @template TChildModel of Model
     *
     * @param  class-string<TChildModel>  $childModelClass
     * @return Builder<TChildModel>
     */
    private function ownerMatchedChildCount(string $childModelClass, string $experimentTable): Builder
    {
        $childModel = new $childModelClass;
        $childTable = $childModel->getTable();
        $experimentOwnerColumns = OwnerTupleColumns::forModelClass(self::class);
        $childOwnerColumns = OwnerTupleColumns::forModelClass($childModelClass);

        /** @var Builder<TChildModel> $childQuery */
        $childQuery = $childModelClass::query();

        if (method_exists($childModelClass, 'scopeWithoutOwnerScope')) {
            $childQuery = $childQuery->withoutGlobalScope(OwnerScope::class);
        }

        $childQuery = $childQuery
            ->selectRaw('count(*)')
            ->whereColumn($childTable . '.experiment_id', $experimentTable . '.id')
            ->where(function (Builder $query) use ($childOwnerColumns, $childTable, $experimentOwnerColumns, $experimentTable): void {
                $query
                    ->where(function (Builder $ownerMatchedQuery) use ($childOwnerColumns, $childTable, $experimentOwnerColumns, $experimentTable): void {
                        $ownerMatchedQuery
                            ->whereColumn(
                                $childTable . '.' . $childOwnerColumns->ownerTypeColumn,
                                $experimentTable . '.' . $experimentOwnerColumns->ownerTypeColumn,
                            )
                            ->whereColumn(
                                $childTable . '.' . $childOwnerColumns->ownerIdColumn,
                                $experimentTable . '.' . $experimentOwnerColumns->ownerIdColumn,
                            );
                    })
                    ->orWhere(function (Builder $globalQuery) use ($childOwnerColumns, $childTable, $experimentOwnerColumns, $experimentTable): void {
                        $globalQuery
                            ->whereNull($childTable . '.' . $childOwnerColumns->ownerTypeColumn)
                            ->whereNull($childTable . '.' . $childOwnerColumns->ownerIdColumn)
                            ->whereNull($experimentTable . '.' . $experimentOwnerColumns->ownerTypeColumn)
                            ->whereNull($experimentTable . '.' . $experimentOwnerColumns->ownerIdColumn);
                    });
            });

        /** @var Builder<TChildModel> $childQuery */
        return $childQuery;
    }

    protected static function resolveOwnerScopeKey(Model $model): string
    {
        if (! static::resolveOwnerScopeConfig()->enabled
            && TrackedProperty::ownerScopeConfig()->enabled
            && $model->getAttribute(static::ownerTypeColumnName()) === null
            && $model->getAttribute(static::ownerIdColumnName()) === null) {
            return OwnerScopeKey::forOwner(OwnerContext::resolve());
        }

        return static::resolveBaseOwnerScopeKey($model);
    }

    /**
     * @param  array{settings?: array<string, mixed>}|null  $preset
     */
    private static function applyPresetSettings(Experiment $experiment, ?array $preset): void
    {
        if (! is_array($preset)) {
            return;
        }

        $presetSettings = is_array($preset['settings'] ?? null) ? $preset['settings'] : [];

        if ($presetSettings === []) {
            $experiment->settings = null;

            return;
        }

        $existingSettings = is_array($experiment->settings) ? $experiment->settings : [];
        $normalizedSettings = [];

        foreach ($presetSettings as $key => $defaultValue) {
            $existingValue = $existingSettings[$key] ?? null;

            if (is_array($defaultValue)) {
                $normalizedSettings[$key] = is_array($existingValue)
                    ? array_replace_recursive($defaultValue, $existingValue)
                    : $defaultValue;

                continue;
            }

            $normalizedSettings[$key] = $existingValue ?? $defaultValue;
        }

        $experiment->settings = $normalizedSettings;
    }

    private static function applySupportedPresetSettings(Experiment $experiment): void
    {
        if (! config('growth.features.preset_modules.enabled', true)) {
            return;
        }

        $supportedModuleType = ExperimentModuleType::tryFrom((string) $experiment->module_type);

        if (! $supportedModuleType instanceof ExperimentModuleType) {
            return;
        }

        /** @var array{settings?: array<string, mixed>} $preset */
        $preset = app(ResolveExperimentPreset::class)->handle($supportedModuleType->value);

        static::applyPresetSettings($experiment, $preset);
    }

    private static function trackedPropertyExists(Experiment $experiment): bool
    {
        if (! static::resolveOwnerScopeConfig()->enabled && ! TrackedProperty::ownerScopeConfig()->enabled) {
            return TrackedProperty::query()
                ->whereKey($experiment->tracked_property_id)
                ->exists();
        }

        if (static::resolveOwnerScopeConfig()->enabled) {
            $property = TrackedProperty::query()
                ->withoutGlobalScope(OwnerScope::class)
                ->whereKey($experiment->tracked_property_id)
                ->first();

            if (! $property instanceof TrackedProperty) {
                return false;
            }

            $propertyColumns = OwnerTupleColumns::forModelClass(TrackedProperty::class);
            $ownerType = $experiment->getAttribute(static::ownerTypeColumnName());
            $ownerId = $experiment->getAttribute(static::ownerIdColumnName());
            $propertyType = $property->getAttribute($propertyColumns->ownerTypeColumn);
            $propertyId = $property->getAttribute($propertyColumns->ownerIdColumn);

            if (! $experiment->exists && $ownerType === null && $ownerId === null && ($propertyType !== null || $propertyId !== null)) {
                $experiment->setAttribute(static::ownerTypeColumnName(), $propertyType);
                $experiment->setAttribute(static::ownerIdColumnName(), $propertyId !== null ? (string) $propertyId : null);
                $ownerType = $propertyType;
                $ownerId = $propertyId;
            }

            if (($ownerType === null) !== ($ownerId === null)) {
                return false;
            }

            if (($propertyType === null) !== ($propertyId === null)) {
                return false;
            }

            if (($ownerType === null) !== ($propertyType === null)) {
                return false;
            }

            if ($ownerType !== null && ((string) $ownerType !== (string) $propertyType
                || (string) $ownerId !== (string) $propertyId)) {
                return false;
            }

            $currentOwner = OwnerContext::resolveConfigured(static::resolveOwnerScopeConfig());

            if ($ownerType === null) {
                return $currentOwner === null;
            }

            return $currentOwner instanceof Model
                && (string) $ownerType === $currentOwner->getMorphClass()
                && (string) $ownerId === (string) $currentOwner->getKey();
        }

        $owner = OwnerContext::resolve();

        OwnerContext::assertResolvedOrExplicitGlobal(
            $owner,
            'Owner scoping is enabled but no owner was resolved while saving a growth experiment.',
        );

        return app(ScopeSignalQueryToOwner::class)
            ->handle(TrackedProperty::query(), $owner)
            ->whereKey($experiment->tracked_property_id)
            ->exists();
    }
}
