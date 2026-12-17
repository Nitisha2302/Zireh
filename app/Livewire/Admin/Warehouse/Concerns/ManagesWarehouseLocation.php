<?php

namespace App\Livewire\Admin\Warehouse\Concerns;

trait ManagesWarehouseLocation
{
    public string $latitude = '';

    public string $longitude = '';

    protected function fillLocationFromCoordinates(mixed $latitude, mixed $longitude): void
    {
        $this->latitude = $latitude !== null && trim((string) $latitude) !== ''
            ? (string) $latitude
            : '';
        $this->longitude = $longitude !== null && trim((string) $longitude) !== ''
            ? (string) $longitude
            : '';
    }

    protected function normalizeLocationInputs(): void
    {
        $this->latitude = trim($this->latitude);
        $this->longitude = trim($this->longitude);
    }

    /**
     * @return array<string, list<string>>
     */
    protected function locationRules(): array
    {
        return [
            'latitude' => ['nullable', 'numeric', 'between:-90,90', 'required_with:longitude'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180', 'required_with:latitude'],
        ];
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array{latitude: ?float, longitude: ?float}
     */
    protected function mapValidatedLocation(array $validated): array
    {
        $lat = $validated['latitude'] ?? null;
        $lng = $validated['longitude'] ?? null;

        return [
            'latitude' => $lat !== null && trim((string) $lat) !== '' ? round((float) $lat, 7) : null,
            'longitude' => $lng !== null && trim((string) $lng) !== '' ? round((float) $lng, 7) : null,
        ];
    }
}
