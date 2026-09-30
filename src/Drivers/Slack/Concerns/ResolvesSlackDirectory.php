<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Slack\Concerns;

use Laravel\Converse\Channel;
use Laravel\Converse\Exceptions\DriverException;
use Laravel\Converse\User;

trait ResolvesSlackDirectory
{
    public function getChannel(string $id): Channel
    {
        $result = $this->api('conversations.info', [
            'channel' => $id,
            'include_num_members' => true,
        ], asForm: true);
        $found = (array) ($result['channel'] ?? []);

        return new Channel(
            id: (string) ($found['id'] ?? $id),
            name: isset($found['name']) ? (string) $found['name'] : null,
            isDirectMessage: (bool) ($found['is_im'] ?? false),
            memberCount: isset($found['num_members']) ? (int) $found['num_members'] : null,
        );
    }

    public function findChannel(string $name): ?Channel
    {
        $name = ltrim($name, '#@');

        try {
            return $this->channelNamed($name, 'public_channel,private_channel');
        } catch (DriverException $driverException) {
            if (! str_contains($driverException->getMessage(), 'missing_scope')) {
                throw $driverException;
            }

            return $this->channelNamed($name, 'public_channel');
        }
    }

    protected function channelNamed(string $name, string $types): ?Channel
    {
        $channels = $this->paginate('conversations.list', ['exclude_archived' => true, 'types' => $types], 'channels');

        foreach ($channels as $channel) {
            if (($channel['name'] ?? null) === $name && ($channel['id'] ?? '') !== '') {
                $id = (string) $channel['id'];

                return new Channel($id, $name, false, null, fn (): Channel => $this->getChannel($id));
            }
        }

        return null;
    }

    public function findUser(string $username): ?User
    {
        $username = ltrim($username, '@');
        $displayNamed = [];

        foreach ($this->paginate('users.list', [], 'members') as $member) {
            if (($member['id'] ?? '') === '' || ($member['deleted'] ?? false) === true) {
                continue;
            }

            if (($member['name'] ?? null) === $username) {
                return $this->member($member);
            }

            if (data_get($member, 'profile.display_name') === $username) {
                $displayNamed[] = $member;
            }
        }

        return count($displayNamed) === 1 ? $this->member($displayNamed[0]) : null;
    }

    /**
     * @param  array<string, mixed>  $member
     */
    protected function member(array $member): User
    {
        return new User(
            id: (string) $member['id'],
            name: (string) (data_get($member, 'profile.display_name') ?: ($member['real_name'] ?? null)) ?: null,
            username: $member['name'] ?? null,
            isBot: (bool) ($member['is_bot'] ?? false),
        );
    }

    public function getUser(string $id): ?User
    {
        $result = rescue(fn (): array => $this->api('users.info', ['user' => $id], asForm: true), [], report: false);
        $user = (array) ($result['user'] ?? []);

        return $user === [] ? null : $this->member([...$user, 'id' => $user['id'] ?? $id]);
    }
}
