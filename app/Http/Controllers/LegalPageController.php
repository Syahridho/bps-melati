<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\Response;

class LegalPageController extends Controller
{
    private const PAGE_MAP = [
        'privacy-policy' => 'legal/privacy-policy',
        'terms' => 'legal/terms',
        'data-deletion' => 'legal/data-deletion',
    ];

    public function __invoke(Request $request, string $slug): Response
    {
        abort_unless(isset(self::PAGE_MAP[$slug]), 404);

        $document = config("legal.documents.{$slug}");
        abort_unless(is_array($document), 404);

        $replacements = [
            ':app_name' => (string) config('legal.app_name', 'Melati (Aplikasi Pelaporan)'),
            ':organization' => (string) config('legal.organization', 'BPS Provinsi Riau'),
            ':contact_email' => (string) config('legal.contact_email', 'bps1400@bps.go.id'),
            ':deletion_days' => (string) config('legal.deletion_days', 30),
        ];

        $resolved = $this->interpolate($document, $replacements);

        /** @var InertiaResponse $inertiaResponse */
        $inertiaResponse = Inertia::render(self::PAGE_MAP[$slug], [
            'document' => $resolved,
            'contact' => [
                'organization' => $replacements[':organization'],
                'email' => $replacements[':contact_email'],
                'app_name' => $replacements[':app_name'],
            ],
            'canonicalUrl' => route($resolved['route_name']),
        ]);

        return $inertiaResponse
            ->toResponse($request)
            ->header('Cache-Control', 'public, max-age=3600');
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $replacements
     * @return array<string, mixed>
     */
    private function interpolate(array $data, array $replacements): array
    {
        foreach ($data as $key => $value) {
            if (is_string($value)) {
                $data[$key] = strtr($value, $replacements);
            } elseif (is_array($value)) {
                $data[$key] = $this->interpolate($value, $replacements);
            }
        }

        return $data;
    }
}
