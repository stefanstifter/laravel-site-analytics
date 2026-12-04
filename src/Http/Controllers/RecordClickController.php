<?php

declare(strict_types=1);

namespace StefanStifter\SiteAnalytics\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;
use StefanStifter\SiteAnalytics\ClickRecorder;
use StefanStifter\SiteAnalytics\Support\Host;

/**
 * Receives the clicks sent by <x-site-analytics::script />. Answers 204 whether or not the click was recorded,
 * so the browser learns nothing about the tracking rules, 422 without a body for malformed requests,
 * and 403 for requests a browser sends from another site.
 */
final class RecordClickController
{
    public function __invoke(Request $request, ClickRecorder $recorder): Response
    {
        if ($this->isCrossSite($request)) {
            return response()->noContent(403);
        }

        $validator = Validator::make($request->only(['label', 'group', 'href', 'page']), [
            'label' => ['required', 'string', 'max:'.ClickRecorder::LABEL_LENGTH],
            'group' => ['nullable', 'string', 'max:'.ClickRecorder::GROUP_LENGTH],
            'href' => ['nullable', 'string', 'max:2048'],
            'page' => ['required', 'string', 'starts_with:/', 'max:2048'],
        ]);

        if ($validator->fails()) {
            return response()->noContent(422);
        }

        $recorder->record($request, $request->input('label'), $request->input('group'), $request->input('href'), $request->input('page'));

        return response()->noContent();
    }

    /**
     * Whether a browser sent this from a page of another site. The script posts to its own origin, so browsers mark
     * its beacons "same-origin" and send this site as Origin. Clients that send neither header are not browsers.
     */
    private function isCrossSite(Request $request): bool
    {
        $fetchSite = strtolower(trim((string) $request->headers->get('Sec-Fetch-Site')));

        if ($fetchSite !== '') {
            return $fetchSite !== 'same-origin';
        }

        $origin = trim((string) $request->headers->get('Origin'));

        if ($origin === '') {
            return false;
        }

        $host = Host::normalize(parse_url($origin, PHP_URL_HOST));

        return $host === null || ! Host::isOwn($host, $request);
    }
}
