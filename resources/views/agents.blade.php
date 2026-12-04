@php
    $agentsRoute = config('site-analytics.routes.name').'agents';
    $agentsUrl = fn (array $filters = []): string => route($agentsRoute, ['period' => $period, ...$filters]);
    $agentLabel = fn (string $key): string => $key === \StefanStifter\SiteAnalytics\Http\Controllers\AgentsController::UNIDENTIFIED_AGENT ? __('Browser-like clients') : $key;
@endphp

<x-site-analytics::layout :title="__('Agents')" :period="$period" :description="__('Which bots and AI agents fetch robots.txt, llms.txt, sitemaps, Markdown and pages, and what they look for that does not exist.')">
    @if($agent !== null || $category !== null)
        <nav class="sa-crumbs" aria-label="{{ __('Filter') }}" data-agents-filter>
            <a href="{{ $agentsUrl() }}" wire:navigate>{{ __('All agents') }}</a>
            <span aria-hidden="true">›</span>
            <span aria-current="page" data-crumb-agent>{{ $agent !== null ? $agentLabel($agent) : ($category === 'unknown' ? __('Unidentified (browser-like)') : \StefanStifter\SiteAnalytics\Detection\Agent::categoryLabel($category)) }}</span>
        </nav>
    @endif

    @unless($hasRequests)
        <x-site-analytics::panel :title="__('No agent requests yet')" data-agents-empty>
            <div class="sa-prose">
                <p>{{ $agent !== null || $category !== null ? __('No requests by this agent in this period.') : __('No agent or machine requests in this period.') }}</p>
                <p>{{ __('Counted are requests for robots.txt, llms.txt, llms-full.txt, sitemaps and .well-known agent files, at any status, so requests for files your site does not have show up too. Also Markdown, and HTML pages fetched by AI agents.') }}</p>
                @foreach($hints as $hint)
                    <p class="sa-error" data-agents-hint>{{ $hint }}</p>
                @endforeach
                <p class="sa-muted">{{ __('Responses served from a CDN cache never reach Laravel, so the numbers are a lower bound.') }}</p>
            </div>
        </x-site-analytics::panel>
    @else
        <x-site-analytics::stats :count="5">
            <x-site-analytics::stat :label="__('Requests')" :value="number_format($summary['requests'])" data-summary-requests="{{ $summary['requests'] }}" />
            <x-site-analytics::stat :label="__('Clients')" :value="number_format($summary['clients'])" :hint="__('Distinct per day')" data-summary-clients="{{ $summary['clients'] }}" />
            <x-site-analytics::stat :label="__('Markdown Served')" :value="number_format($summary['markdown_served'])" data-summary-markdown-served="{{ $summary['markdown_served'] }}" />
            <x-site-analytics::stat :label="__('llms.txt Fetches')" :value="number_format($summary['llms'])" data-summary-llms="{{ $summary['llms'] }}" />
            <x-site-analytics::stat :label="__('Missing')" :value="number_format($summary['missing'])" :hint="__('404 or 410')" data-summary-missing="{{ $summary['missing'] }}" />
        </x-site-analytics::stats>

        <x-site-analytics::panel :title="__('Requests per Day')" :padded="false" data-chart="daily-agent-requests">
            <x-site-analytics::line-chart
                :chart="$chart"
                :label="__('Line chart of agent requests per day from :start to :end. Exact values are in the daily breakdown.', ['start' => $days->first()['label'], 'end' => $days->last()['label']])"
            />
        </x-site-analytics::panel>

        <div class="sa-grid">
            <x-site-analytics::panel :title="__('Agents')" :padded="false" data-table="agents">
                <x-site-analytics::table>
                    <thead>
                        <tr>
                            <th scope="col">{{ __('Agent') }}</th>
                            <th scope="col" class="sa-num">{{ __('Requests') }}</th>
                            <th scope="col" class="sa-num">{{ __('Clients') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($agents as $row)
                            <tr data-agent="{{ $row['key'] }}" data-category="{{ $row['category'] }}" data-requests="{{ $row['requests'] }}">
                                <td>
                                    <a href="{{ $agentsUrl(['agent' => $row['key']]) }}" wire:navigate class="sa-link">{{ $row['label'] }}</a>
                                    <div class="sa-sub">{{ $row['category_label'] }}</div>
                                    <div class="sa-bar-track"><div class="sa-bar-fill" style="width: {{ $row['share'] }}%"></div></div>
                                </td>
                                <td class="sa-num">{{ number_format($row['requests']) }}</td>
                                <td class="sa-num">{{ number_format($row['clients']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </x-site-analytics::table>
            </x-site-analytics::panel>

            <x-site-analytics::panel :title="__('Categories')" data-panel="categories">
                <div class="sa-stack">
                    @foreach($categories as $row)
                        <div data-category="{{ $row['category'] }}" data-requests="{{ $row['requests'] }}">
                            <div class="sa-bar-head">
                                <a href="{{ $agentsUrl(['category' => $row['category']]) }}" wire:navigate class="sa-bar-label">{{ $row['label'] }}</a>
                                <span class="sa-bar-value">{{ ($row['share'] === 0 ? '<1' : $row['share']).'% · '.number_format($row['requests']) }}</span>
                            </div>
                            <div class="sa-bar-track"><div class="sa-bar-fill" style="width: {{ $row['share'] }}%"></div></div>
                        </div>
                    @endforeach
                </div>
                <p class="sa-note">{{ __('Agents name themselves in the user agent, which is not verified. Browser-like clients are people or agents posing as a browser.') }}</p>
            </x-site-analytics::panel>

            <x-site-analytics::panel :title="__('Resources')" data-panel="resources">
                <x-slot:actions><span class="sa-caps">{{ __('Requests') }}</span></x-slot:actions>
                <ol class="sa-list">
                    @foreach($resources as $row)
                        <li data-resource="{{ $row['key'] }}" data-requests="{{ $row['requests'] }}">
                            <x-site-analytics::bar :label="$row['label']" :value="$row['statuses']" :share="$row['share']" />
                        </li>
                    @endforeach
                </ol>
            </x-site-analytics::panel>

            <x-site-analytics::panel :title="__('Missing Files')" data-panel="missing">
                <x-slot:actions><span class="sa-caps">{{ __('Requests') }}</span></x-slot:actions>
                @if($missingFiles->isEmpty())
                    <x-site-analytics::empty>{{ __('No requests for missing files in this period.') }}</x-site-analytics::empty>
                @else
                    <ol class="sa-list">
                        @foreach($missingFiles as $row)
                            <li data-missing="{{ $row['label'] }}" data-requests="{{ $row['requests'] }}">
                                <x-site-analytics::bar :label="$row['label']" :value="number_format($row['requests'])" :share="$row['share']" />
                            </li>
                        @endforeach
                    </ol>
                    <p class="sa-note">{{ __('Files agents looked for that your site does not have. Worth adding if they keep asking.') }}</p>
                @endif
            </x-site-analytics::panel>

            <x-site-analytics::panel :title="__('Markdown')" data-panel="markdown">
                <x-slot:actions>
                    <span class="sa-caps" data-markdown-via>{{ __('Accept :accept · .md :extension', ['accept' => number_format($markdownVia['accept'] ?? 0), 'extension' => number_format($markdownVia['extension'] ?? 0)]) }}</span>
                </x-slot:actions>
                @if($summary['markdown_not_served'] > 0)
                    <p class="sa-lead" data-markdown-not-served="{{ $summary['markdown_not_served'] }}">{{ trans_choice(':count request asked for Markdown and got something else, usually HTML.|:count requests asked for Markdown and got something else, usually HTML.', $summary['markdown_not_served'], ['count' => number_format($summary['markdown_not_served'])]) }}</p>
                @endif
                @if($markdownPages->isEmpty())
                    <x-site-analytics::empty>{{ __('No Markdown requests in this period.') }}</x-site-analytics::empty>
                @else
                    <ol class="sa-list">
                        @foreach($markdownPages as $row)
                            <li data-markdown-page="{{ $row['label'] }}" data-requests="{{ $row['requests'] }}">
                                <x-site-analytics::bar :label="$row['label']" :value="number_format($row['requests'])" :share="$row['share']" :href="url('/'.ltrim($row['label'], '/'))" />
                            </li>
                        @endforeach
                    </ol>
                @endif
            </x-site-analytics::panel>

            <x-site-analytics::panel :title="__('Pages Fetched by AI Agents')" data-panel="pages">
                <x-slot:actions><span class="sa-caps">{{ __('Requests') }}</span></x-slot:actions>
                @if($pages->isEmpty())
                    <x-site-analytics::empty>{{ config('site-analytics.agents.html_page_views', true) ? __('No HTML pages fetched by AI agents in this period.') : __('HTML pages are not tracked. Set agents.html_page_views to true to count them.') }}</x-site-analytics::empty>
                @else
                    <ol class="sa-list">
                        @foreach($pages as $row)
                            <li data-page="{{ $row['label'] }}" data-requests="{{ $row['requests'] }}">
                                <x-site-analytics::bar :label="$row['label']" :value="number_format($row['requests'])" :share="$row['share']" :href="url('/'.ltrim($row['label'], '/'))" />
                            </li>
                        @endforeach
                    </ol>
                @endif
            </x-site-analytics::panel>

            <x-site-analytics::panel :title="__('Unidentified Clients')" data-panel="unidentified">
                <p class="sa-lead" data-browser-like="{{ $unidentified['browser_like'] }}">{{ trans_choice(':count request from a browser-like client|:count requests from browser-like clients', $unidentified['browser_like'], ['count' => number_format($unidentified['browser_like'])]) }}</p>
                @if($unidentified['bots']->isNotEmpty())
                    <ol class="sa-list">
                        @foreach($unidentified['bots'] as $row)
                            <li data-unidentified-bot="{{ $row['label'] }}" data-requests="{{ $row['requests'] }}">
                                <x-site-analytics::bar :label="$row['label']" :value="number_format($row['requests'])" :share="$row['share']" />
                            </li>
                        @endforeach
                    </ol>
                    <p class="sa-note">{{ __('Bots outside the agent list, by product and version. Name them with agents.user_agents in config/site-analytics.php.') }}</p>
                @endif
            </x-site-analytics::panel>
        </div>

        @if($hints !== [])
            <div class="sa-stack" data-agents-hints>
                @foreach($hints as $hint)
                    <p class="sa-note" data-agents-hint>{{ $hint }}</p>
                @endforeach
            </div>
        @endif

        <details class="sa-details" data-daily-breakdown>
            <summary>
                {{ __('Daily Breakdown') }}
                <svg viewBox="0 0 16 16" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M4.22 6.22a.75.75 0 0 1 1.06 0L8 8.94l2.72-2.72a.75.75 0 1 1 1.06 1.06l-3.25 3.25a.75.75 0 0 1-1.06 0L4.22 7.28a.75.75 0 0 1 0-1.06Z" clip-rule="evenodd" /></svg>
            </summary>

            <x-site-analytics::table>
                <thead>
                    <tr>
                        <th scope="col">{{ __('Date') }}</th>
                        <th scope="col" class="sa-num">{{ __('Requests') }}</th>
                        <th scope="col" class="sa-num">{{ __('Clients') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($days->reverse() as $day)
                        <tr data-day="{{ $day['date'] }}" data-requests="{{ $day['requests'] }}">
                            <td>{{ $day['label'] }}</td>
                            <td class="sa-num">{{ number_format($day['requests']) }}</td>
                            <td class="sa-num">{{ number_format($day['clients']) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </x-site-analytics::table>
        </details>
    @endunless
</x-site-analytics::layout>
