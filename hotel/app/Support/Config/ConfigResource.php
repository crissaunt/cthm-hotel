<?php

namespace App\Support\Config;

use App\Models\Property;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * One kind of hotel configuration (room types, floors, payment methods, ...).
 *
 * Field definition keys:
 *   name, label, type (text|textarea|integer|decimal|boolean|select|time|date|relation|multirelation),
 *   required, readonly, list (show as a table column), options (select), min, max,
 *   unique, unique_global, resource + value (relation / multirelation), relation (multirelation
 *   method on the model), after_or_equal (date), rules (extra Laravel rules), help,
 *   default (the value saved when the field is left blank).
 */
final class ConfigResource
{
    /**
     * @param  class-string<Model>  $model
     * @param  list<array<string, mixed>>  $fields
     * @param  (Closure(array<string, mixed>): array<string, string>)|null  $check  Looks at the whole record before it is saved. Returns field => message for what is wrong.
     */
    public function __construct(
        public readonly string $key,
        public readonly string $label,
        public readonly string $group,
        public readonly string $description,
        public readonly string $model,
        public readonly string $title,
        public readonly array $fields,
        public readonly string $orderBy = 'id',
        public readonly ?string $codePrefix = null,
        public readonly ?Closure $check = null,
    ) {}

    public function table(): string
    {
        return (new $this->model)->getTable();
    }

    /**
     * @return Builder<Model>
     */
    public function query(Property $property): Builder
    {
        return $this->model::query()
            ->where('property_id', $property->getKey())
            ->with($this->relationNames())
            ->orderBy($this->orderBy)
            ->orderBy('id');
    }

    public function find(Property $property, int $id): Model
    {
        return $this->query($property)->findOrFail($id);
    }

    /**
     * @return array<string, string> input name => model relation method
     */
    public function multiRelations(): array
    {
        $map = [];
        foreach ($this->fields as $field) {
            if ($field['type'] === 'multirelation') {
                $map[$field['name']] = $field['relation'];
            }
        }

        return $map;
    }

    /**
     * @return list<string>
     */
    public function relationNames(): array
    {
        return array_values($this->multiRelations());
    }

    /**
     * Validation rules for create ($record null) or update.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(Property $property, ?Model $record): array
    {
        $rules = [];

        foreach ($this->fields as $field) {
            if ($field['readonly'] ?? false) {
                continue;
            }

            $name = $field['name'];
            $required = (bool) ($field['required'] ?? false);

            if ($field['type'] === 'boolean') {
                $rules[$name] = ['sometimes', 'boolean'];

                continue;
            }

            $presence = $record === null
                ? [$required ? 'required' : 'nullable']
                : ['sometimes', $required ? 'required' : 'nullable'];

            if ($field['type'] === 'multirelation') {
                $related = ConfigRegistry::get($field['resource']);
                $rules[$name] = ['sometimes', 'array'];
                $rules[$name.'.*'] = [
                    'integer',
                    Rule::exists($related->table(), 'id')->where('property_id', $property->getKey()),
                ];

                continue;
            }

            $rules[$name] = [...$presence, ...$this->typeRules($field, $property)];

            if ($field['unique'] ?? false) {
                $unique = Rule::unique($this->table(), $name)->ignore($record?->getKey());
                if (! ($field['unique_global'] ?? false)) {
                    $unique->where('property_id', $property->getKey());
                }
                $rules[$name][] = $unique;
            }

            foreach ($field['rules'] ?? [] as $extra) {
                $rules[$name][] = $extra;
            }
        }

        return $rules;
    }

    /**
     * @param  array<string, mixed>  $field
     * @return list<mixed>
     */
    private function typeRules(array $field, Property $property): array
    {
        $bounds = [];
        if (isset($field['min'])) {
            $bounds[] = 'min:'.$field['min'];
        }
        if (isset($field['max']) && in_array($field['type'], ['integer', 'decimal'], true)) {
            $bounds[] = 'max:'.$field['max'];
        }

        return match ($field['type']) {
            'text' => ['string', 'max:'.($field['max'] ?? 255)],
            'textarea' => ['string', 'max:5000'],
            'integer' => ['integer', ...$bounds],
            'decimal' => ['numeric', ...$bounds],
            'select' => [Rule::in($field['options'])],
            'time' => ['date_format:H:i'],
            'date' => isset($field['after_or_equal'])
                ? ['date_format:Y-m-d', 'after_or_equal:'.$field['after_or_equal']]
                : ['date_format:Y-m-d'],
            'relation' => [
                Rule::exists(ConfigRegistry::get($field['resource'])->table(), $field['value'] ?? 'id')
                    ->where('property_id', $property->getKey()),
            ],
            default => [],
        };
    }

    /**
     * The record as the API returns it: every field, typed.
     *
     * @return array<string, mixed>
     */
    public function serialize(Model $record): array
    {
        $data = ['id' => $record->getKey()];

        foreach ($this->fields as $field) {
            $name = $field['name'];

            if ($field['type'] === 'multirelation') {
                $data[$name] = $record->{$field['relation']}->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all();

                continue;
            }

            $value = $record->getAttribute($name);

            $data[$name] = $value === null ? null : match ($field['type']) {
                'boolean' => (bool) $value,
                'integer' => (int) $value,
                'decimal' => (float) $value,
                'date' => substr((string) $value, 0, 10),
                'time' => substr((string) $value, 0, 5),
                'relation' => ($field['value'] ?? 'id') === 'id' ? (int) $value : $value,
                default => $value,
            };
        }

        return $data;
    }

    /**
     * What the frontend needs to build the table and the form.
     *
     * @return array<string, mixed>
     */
    public function schema(): array
    {
        return [
            'key' => $this->key,
            'label' => $this->label,
            'group' => $this->group,
            'description' => $this->description,
            'title' => $this->title,
            'fields' => array_map(
                fn (array $field) => array_diff_key($field, ['rules' => true, 'relation' => true]),
                $this->fields,
            ),
        ];
    }

    /**
     * Fills a blank field that has a default with that default. On create a field that was not sent at all
     * gets its default too, so a blank order or status never reaches a NOT NULL column as null.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    public function withDefaults(array $validated, bool $creating): array
    {
        foreach ($this->fields as $field) {
            if (! array_key_exists('default', $field)) {
                continue;
            }

            $name = $field['name'];
            $sent = array_key_exists($name, $validated);

            if (($sent && $validated[$name] === null) || (! $sent && $creating)) {
                $validated[$name] = $field['default'];
            }
        }

        return $validated;
    }

    /**
     * Runs the resource's own check on the record as it would be saved.
     *
     * @param  array<string, mixed>  $values
     */
    public function assertValid(array $values): void
    {
        $errors = $this->check === null ? [] : ($this->check)($values);

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    public function nextCode(): ?string
    {
        if ($this->codePrefix === null) {
            return null;
        }

        $next = ((int) $this->model::query()->max('id')) + 1;

        return $this->codePrefix.str_pad((string) $next, 5, '0', STR_PAD_LEFT);
    }
}
