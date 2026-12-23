<?php

namespace Nikba\Nine;

use Illuminate\Http\Client\Response;
use InvalidArgumentException;

trait ManagesPromotions
{
    public function autorepublisher(string $id): array
    {
        $path = $this->path($id).'/autorepublisher';

        return $this->checked($this->localizedRequest()->get($path),
            static fn (array $data) => is_bool($data['enabled'] ?? null)
                && (! isset($data['schedule']) || is_array($data['schedule'])));
    }

    /** Each scheduled republication is paid. Disabling remains possible with paid actions off. */
    public function setAutorepublisher(string $id, mixed $enabled, array $schedule = []): array
    {
        $path = $this->path($id).'/autorepublisher';
        if (! is_bool($enabled)) {
            throw new InvalidArgumentException('Expected a boolean enabled flag');
        }
        $body = ['enabled' => $enabled];
        if ($enabled) {
            $this->ensurePaidAllowed();
            $body['schedule'] = $this->weeklySchedule($schedule);
        }

        return $this->success($this->localizedRequest()->put($path, $body));
    }

    private function weeklySchedule(array $schedule): array
    {
        $days = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];
        $hasSlot = false;
        foreach ($schedule as $day => $entry) {
            if (! in_array($day, $days, true) || ! is_array($entry) || ! is_bool($entry['enabled'] ?? null)) {
                throw new InvalidArgumentException('Expected a weekday and a boolean enabled flag');
            }
            $times = $entry['times'] ?? [];
            if (! is_array($times) || ! array_is_list($times) || ($entry['enabled'] && ! $times)) {
                throw new InvalidArgumentException("Invalid times for $day");
            }
            foreach ($times as $time) {
                if (! is_string($time) || ! preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9](?::[0-5][0-9])?$/D', $time)) {
                    throw new InvalidArgumentException("Invalid time for $day");
                }
            }
            $hasSlot = $hasSlot || $entry['enabled'];
            $schedule[$day] = ['enabled' => $entry['enabled'], 'times' => $times];
        }
        if (! $hasSlot) {
            throw new InvalidArgumentException('Enable at least one weekly time slot');
        }

        return $schedule;
    }

    public function label(string $id): array
    {
        $path = $this->path($id).'/label';

        return $this->labelResult($this->localizedRequest()->get($path), true);
    }

    public function applyLabel(string $id, int $label, int $duration = 3): array
    {
        $this->ensurePaidAllowed();
        $path = $this->path($id).'/label';
        if ($label < 1 || ! in_array($duration, [1, 3, 7], true)) {
            throw new InvalidArgumentException('Expected a positive label ID and a duration of 1, 3 or 7 days');
        }

        return $this->labelResult($this->localizedRequest(compact('label', 'duration'))->post($path));
    }

    public function removeLabel(string $id): array
    {
        $path = $this->path($id).'/label';

        return $this->labelResult($this->localizedRequest()->delete($path));
    }

    private function labelResult(Response $response, bool $options = false): array
    {
        return $this->checked($response, static fn (array $data) => is_array($data['settings'] ?? null)
            && (! $options || is_array($data['available_options'] ?? null)));
    }

    public function boosterSettings(string $id): array
    {
        $path = $this->path($id).'/booster/settings';

        return $this->checked($this->localizedRequest()->get($path),
            static fn (array $data) => is_string($data['state'] ?? null)
                && (! isset($data['ad_id']) || (string) $data['ad_id'] === $id));
    }

    /** Starts, updates or resumes the booster. Prices are integer bani. */
    public function setBoosterSettings(string $id, int $clickPrice, int $dailyLimit, int $period): void
    {
        $this->ensurePaidAllowed();
        $path = $this->path($id).'/booster/settings';
        if ($clickPrice < 100 || $clickPrice > 700 || $dailyLimit < max(1000, $clickPrice)
            || ! in_array($period, [1, 3, 7, 14, 21, 30, 45, 60, 999], true)) {
            throw new InvalidArgumentException('Invalid booster price, daily limit or period');
        }
        $this->success($this->localizedRequest()->post($path, [
            'click_price' => $clickPrice, 'daily_limit' => $dailyLimit, 'period' => $period,
        ]));
    }

    public function pauseBooster(string $id): void
    {
        $path = $this->path($id).'/booster/pause';
        $this->success($this->localizedRequest()->post($path));
    }

    public function startPackage(string $id, string $name, mixed $autoRenew = false): void
    {
        $this->ensurePaidAllowed();
        $this->path($id);
        if (! in_array($name, ['lite', 'plus', 'turbo'], true) || ! is_bool($autoRenew)) {
            throw new InvalidArgumentException('Expected lite, plus or turbo and a boolean renewal flag');
        }
        $this->success($this->request()->post('package/start', [
            'ad_id' => $id, 'package_name' => $name, 'package_renew_automatically' => $autoRenew ? 'on' : 'off',
        ]));
    }
}
