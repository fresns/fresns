<?php

/*
 * Fresns (https://fresns.org)
 * Copyright (C) 2021-Present Jevan Tang
 * Released under the Apache-2.0 License.
 */

namespace App\Fresns\Account\Http\Middleware;

use App\Helpers\ConfigHelper;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;

class FresnsCallback
{
    public function handle(Request $request, Closure $next)
    {
        $postMessageKey = $request->callbackKey ?? $request->postMessageKey;
        if ($postMessageKey && $postMessageKey != '{postMessageKey}') {
            Cookie::queue(Cookie::make('fresns_post_message_key', $postMessageKey, null, '/', null, false, false));
        }
        View::share('postMessageKey', $postMessageKey ?: Cookie::get('fresns_post_message_key'));

        if ($postMessageKey == '{postMessageKey}') {
            Cookie::queue(Cookie::forget('fresns_post_message_key'));
        }

        // the cookie is not encrypted, so its value is checked as well
        $redirectURL = $request->redirectURL;
        if ($redirectURL) {
            $redirectURL = $this->getRedirectUrl(is_string($redirectURL) ? urldecode($redirectURL) : null);

            Cookie::queue($redirectURL ? Cookie::make('fresns_redirect_url', $redirectURL) : Cookie::forget('fresns_redirect_url'));
        } else {
            $redirectURL = $this->getRedirectUrl(Cookie::get('fresns_redirect_url'));
        }
        View::share('redirectURL', $redirectURL);

        $request->attributes->set('fresns_redirect_url', $redirectURL);

        return $next($request);
    }

    // get redirect url (the login token is sent to this url, so only urls of this site are allowed)
    private function getRedirectUrl(mixed $url): ?string
    {
        // browsers treat a backslash as a slash and ignore control characters
        if (! is_string($url) || preg_match('/[\x00-\x1F\x7F\\\\]/', $url)) {
            return null;
        }

        // relative path, but not a protocol-relative url
        if (Str::startsWith($url, '/') && ! Str::startsWith($url, '//')) {
            return $url;
        }

        $scheme = Str::lower((string) parse_url($url, PHP_URL_SCHEME));
        $host = Str::lower((string) parse_url($url, PHP_URL_HOST));

        $siteHosts = array_filter([
            Str::lower(request()->getHost()),
            Str::lower((string) parse_url((string) config('app.url'), PHP_URL_HOST)),
            Str::lower((string) parse_url(ConfigHelper::fresnsSiteUrl(), PHP_URL_HOST)),
        ]);

        if (in_array($scheme, ['http', 'https']) && in_array($host, $siteHosts, true)) {
            return $url;
        }

        return null;
    }
}
