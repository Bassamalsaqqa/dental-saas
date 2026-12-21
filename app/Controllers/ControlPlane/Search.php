<?php

namespace App\Controllers\ControlPlane;

use App\Controllers\BaseController;
use App\Models\ClinicModel;
use App\Models\UserModel;

class Search extends BaseController
{
    /**
     * GET /controlplane/search/global
     */
    public function global()
    {
        $query = trim((string) $this->request->getGet('q'));
        $results = [
            'clinics' => [],
            'users' => [],
            'links' => [],
        ];

        if (mb_strlen($query) < 2) {
            return $this->response->setJSON(['results' => $results]);
        }

        $clinics = (new ClinicModel())
            ->select('id, name, domain, slug, uuid')
            ->groupStart()
                ->orLike('name', $query, 'both')
                ->orLike('slug', $query, 'both')
                ->orLike('uuid', $query, 'both')
                ->orLike('domain', $query, 'both')
            ->groupEnd()
            ->orderBy('name', 'ASC')
            ->limit(5)
            ->findAll();

        foreach ($clinics as $clinic) {
            $results['clinics'][] = [
                'id' => (int) ($clinic['id'] ?? 0),
                'name' => $clinic['name'] ?? '',
                'domain' => $clinic['domain'] ?? '',
            ];
        }

        $users = (new UserModel())
            ->select('id, email, first_name, last_name')
            ->groupStart()
                ->orLike('email', $query, 'both')
                ->orLike('first_name', $query, 'both')
                ->orLike('last_name', $query, 'both')
            ->groupEnd()
            ->orderBy('email', 'ASC')
            ->limit(5)
            ->findAll();

        foreach ($users as $user) {
            $name = trim((string) (($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? '')));
            $results['users'][] = [
                'id' => (int) ($user['id'] ?? 0),
                'email' => $user['email'] ?? '',
                'name' => $name !== '' ? $name : null,
            ];
        }

        $results['links'] = \App\Libraries\PlatformNavigation::search($query);
        return $this->response->setJSON(['results' => $results]);
    }
}
