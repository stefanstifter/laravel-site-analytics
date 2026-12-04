<x-site-analytics::layout :title="__('Overview')" :period="$period" :description="__('How many people visit, where they come from and what they look at.')">
    <x-site-analytics::stats :count="2 + (int) isset($summary['website_clicks']) + (int) isset($summary['searches']) + (int) isset($summary['clicks']) + (int) isset($summary['bot_page_views']) + (int) isset($summary['ai_visitors'])">
        <x-site-analytics::stat :label="__('Visitors')" :value="number_format($summary['total_visitors'])" :hint="__('Sum of daily visitors')" data-summary-visitors="{{ $summary['total_visitors'] }}" />
        <x-site-analytics::stat :label="__('Page Views')" :value="number_format($summary['page_views'])" data-summary-page-views="{{ $summary['page_views'] }}" />
        @isset($summary['ai_visitors'])
            <x-site-analytics::stat :label="__('From AI Assistants')" :value="number_format($summary['ai_visitors'])" :hint="__('Visitors from ChatGPT, Perplexity and others')" data-summary-ai-visitors="{{ $summary['ai_visitors'] }}" />
        @endisset
        @isset($summary['website_clicks'])
            <x-site-analytics::stat :label="__('Website Clicks')" :value="number_format($summary['website_clicks'])" :hint="__('Visitors sent to external sites')" data-summary-website-clicks="{{ $summary['website_clicks'] }}" />
        @endisset
        @isset($summary['clicks'])
            <x-site-analytics::stat :label="__('Clicks')" :value="number_format($summary['clicks'])" :hint="__('On tracked links and buttons')" data-summary-clicks="{{ $summary['clicks'] }}" />
        @endisset
        @isset($summary['searches'])
            <x-site-analytics::stat :label="__('Searches')" :value="number_format($summary['searches'])" data-summary-searches="{{ $summary['searches'] }}" />
        @endisset
        @isset($summary['bot_page_views'])
            <x-site-analytics::stat :label="__('Bot Page Views')" :value="number_format($summary['bot_page_views'])" :hint="__(':percent% of all page views', ['percent' => $summary['bot_share']])" data-summary-bot-page-views="{{ $summary['bot_page_views'] }}" data-summary-bot-share="{{ $summary['bot_share'] }}" />
        @endisset
    </x-site-analytics::stats>

    <x-site-analytics::panel :title="__('Visitors per Day')" :padded="false" data-chart="daily-visitors">
        <x-slot:actions>
            <span>
                <span data-summary-average-daily="{{ $summary['average_daily_visitors'] }}">{{ __('Avg :count / day', ['count' => number_format($summary['average_daily_visitors'], $summary['average_daily_visitors'] >= 10 ? 0 : 1)]) }}</span>
                @if($summary['peak_day'] && $summary['peak_visitors'] > 0)
                    · <span data-summary-peak-visitors="{{ $summary['peak_visitors'] }}">{{ __('Peak :count on :day', ['count' => number_format($summary['peak_visitors']), 'day' => $summary['peak_day']]) }}</span>
                @endif
            </span>
        </x-slot:actions>

        <x-site-analytics::line-chart
            :chart="$chart"
            :label="__('Line chart of visitors per day from :start to :end. Exact values are in the daily breakdown.', ['start' => $days->first()['label'], 'end' => $days->last()['label']])"
        />
    </x-site-analytics::panel>

    <div class="sa-grid">
        <x-site-analytics::panel :title="__('Top Pages')" data-panel="pages">
            <x-slot:actions><span class="sa-caps">{{ __('Visitors') }}</span></x-slot:actions>
            <x-site-analytics::ranked-list :items="$pages" :empty="__('No page views in this period.')" :link="fn (string $uri): string => url('/'.ltrim($uri, '/'))" />
        </x-site-analytics::panel>

        <x-site-analytics::panel :title="__('Referrers')" data-panel="referrers">
            <x-slot:actions><span class="sa-caps">{{ __('Visitors') }}</span></x-slot:actions>
            <x-site-analytics::ranked-list :items="$referrers" :empty="__('No visitors arrived from other sites in this period.')" :link="fn (string $host): ?string => str_contains($host, '://') ? null : 'https://'.$host" />
        </x-site-analytics::panel>

        <x-site-analytics::panel :title="__('AI Assistants')" data-panel="ai-assistants">
            <x-slot:actions><span class="sa-caps">{{ __('Visitors') }}</span></x-slot:actions>
            <x-site-analytics::ranked-list :items="$aiAssistants" :empty="__('No visitors arrived from AI assistants in this period.')" />
            <p class="sa-note">{{ __('From links in ChatGPT, Perplexity, Copilot, Gemini, Claude and others. Many assistant apps send no referrer, so there may be more.') }}</p>
        </x-site-analytics::panel>

        <x-site-analytics::panel :title="__('Countries')" data-panel="countries">
            <x-slot:actions><span class="sa-caps">{{ __('Visitors') }}</span></x-slot:actions>
            @if($countryDatabase !== 'ok')
                <p class="sa-lead" data-country-database="{{ $countryDatabase }}">
                    {{ $countryDatabase === 'missing' ? __('No countries are recorded until the country database is installed.') : __('The country database is outdated, so some countries may be wrong.') }}
                    @if(Route::has(config('site-analytics.routes.name').'system'))
                        <a href="{{ route(config('site-analytics.routes.name').'system') }}" wire:navigate>{{ __('Open System') }} →</a>
                    @endif
                </p>
            @endif
            <x-site-analytics::ranked-list :items="$countries" :empty="__('No visits in this period.')" />
            <p class="sa-note">{!! __('IP geolocation by :link', ['link' => '<a href="https://db-ip.com" target="_blank" rel="noopener">DB-IP</a>']) !!}</p>
        </x-site-analytics::panel>

        <x-site-analytics::panel :title="__('Devices')" data-devices>
            <div class="sa-stack">
                @forelse($devices as $device)
                    <x-site-analytics::bar
                        :label="$device['label']"
                        :value="($device['share'] === 0 && $device['visitors'] > 0 ? '<1' : $device['share']).'% · '.number_format($device['visitors'])"
                        :share="$device['share']"
                        data-device="{{ $device['type'] }}"
                        data-device-visitors="{{ $device['visitors'] }}"
                        data-device-share="{{ $device['share'] }}"
                    />
                @empty
                    <x-site-analytics::empty>{{ __('No visits in this period.') }}</x-site-analytics::empty>
                @endforelse
            </div>
        </x-site-analytics::panel>

        <x-site-analytics::panel :title="__('Campaigns')" data-panel="campaigns">
            <x-slot:actions><span class="sa-caps">{{ __('Visitors') }}</span></x-slot:actions>
            <x-site-analytics::ranked-list :items="$campaigns" :empty="__('No visits from links with UTM tags in this period.')" />
        </x-site-analytics::panel>

        <x-site-analytics::panel :title="__('Bots')" data-panel="bots">
            <x-slot:actions><span class="sa-caps">{{ __('Page Views') }}</span></x-slot:actions>
            @if($bots['page_views'] === 0)
                <x-site-analytics::empty>{{ config('site-analytics.ignore_robots') ? __('Bots are not recorded. Set ignore_robots to false in config/site-analytics.php to count their page views here, apart from your visitors.') : __('No bot page views in this period.') }}</x-site-analytics::empty>
            @else
                <div class="sa-stack">
                    @foreach($bots['categories'] as $category)
                        <x-site-analytics::bar
                            :label="$category['label']"
                            :value="($category['share'] === 0 ? '<1' : $category['share']).'% · '.number_format($category['page_views'])"
                            :share="$category['share']"
                            data-bot-category="{{ $category['category'] }}"
                            data-page-views="{{ $category['page_views'] }}"
                        />
                    @endforeach
                </div>
                <h3 class="sa-caps sa-subtitle">{{ __('Top Bots') }}</h3>
                <ol class="sa-list">
                    @foreach($bots['agents'] as $agent)
                        <li data-bot="{{ $agent['name'] }}" data-bot-category="{{ $agent['category'] }}" data-page-views="{{ $agent['page_views'] }}">
                            <x-site-analytics::bar :label="$agent['name'].' · '.$agent['category_label']" :value="number_format($agent['page_views'])" :share="$agent['share']" />
                        </li>
                    @endforeach
                </ol>
                <p class="sa-note">{{ __('Bots name themselves in the user agent, which is not verified. They are never counted as visitors.') }}</p>
            @endif
        </x-site-analytics::panel>
    </div>

    <details class="sa-details" data-daily-breakdown>
        <summary>
            {{ __('Daily Breakdown') }}
            <svg viewBox="0 0 16 16" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M4.22 6.22a.75.75 0 0 1 1.06 0L8 8.94l2.72-2.72a.75.75 0 1 1 1.06 1.06l-3.25 3.25a.75.75 0 0 1-1.06 0L4.22 7.28a.75.75 0 0 1 0-1.06Z" clip-rule="evenodd" /></svg>
        </summary>

        <x-site-analytics::table>
            <thead>
                <tr>
                    <th scope="col">{{ __('Date') }}</th>
                    <th scope="col" class="sa-num">{{ __('Visitors') }}</th>
                    <th scope="col" class="sa-num">{{ __('Page Views') }}</th>
                    <th scope="col" class="sa-num" title="{{ __('Share of visitors on a phone or tablet') }}">{{ __('Mobile') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach($days->reverse() as $day)
                    <tr data-day="{{ $day['date'] }}" data-visitors="{{ $day['visitors'] }}" data-page-views="{{ $day['page_views'] }}">
                        <td>{{ $day['label'] }}</td>
                        <td class="sa-num">{{ number_format($day['visitors']) }}</td>
                        <td class="sa-num">{{ number_format($day['page_views']) }}</td>
                        <td class="sa-num" data-mobile-share="{{ $day['mobile_share'] ?? '' }}">{{ $day['mobile_share'] === null ? '–' : $day['mobile_share'].'%' }}</td>
                    </tr>
                @endforeach
            </tbody>
        </x-site-analytics::table>
    </details>
</x-site-analytics::layout>
