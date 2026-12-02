<?php

if (!defined('ABSPATH')) {
    exit;
}

class Kiwi_Landing_Page_Router
{
    private const PRIMARY_CTA_PLACEHOLDER = '{{KIWI_PRIMARY_CTA_HREF}}';
    private const DEFAULT_FILESYSTEM_ASSET_BASE_URL = 'https://backend.kiwimobile.de/wp-content/uploads/assets/';

    private $config;
    private $landing_page_session_repository;
    private $plugin_base_url;
    private $tracking_capture_service;
    private $primary_cta_resolver;
    private $landing_kpi_service;
    private $device_context_normalizer;
    private $client_ip_resolver;

    public function __construct(
        Kiwi_Config $config,
        Kiwi_Landing_Page_Session_Repository $landing_page_session_repository,
        string $plugin_base_url,
        ?Kiwi_Tracking_Capture_Service $tracking_capture_service = null,
        ?Kiwi_Landing_Primary_Cta_Resolver $primary_cta_resolver = null,
        ?Kiwi_Landing_Kpi_Service $landing_kpi_service = null,
        ?Kiwi_Device_Context_Normalizer $device_context_normalizer = null,
        ?Kiwi_Client_Ip_Resolver $client_ip_resolver = null
    ) {
        $this->config = $config;
        $this->landing_page_session_repository = $landing_page_session_repository;
        $this->plugin_base_url = rtrim($plugin_base_url, '/\\') . '/';
        $this->tracking_capture_service = $tracking_capture_service;
        $this->primary_cta_resolver = $primary_cta_resolver;
        $this->landing_kpi_service = $landing_kpi_service;
        $this->device_context_normalizer = $device_context_normalizer instanceof Kiwi_Device_Context_Normalizer
            ? $device_context_normalizer
            : new Kiwi_Device_Context_Normalizer();
        $this->client_ip_resolver = $client_ip_resolver instanceof Kiwi_Client_Ip_Resolver
            ? $client_ip_resolver
            : new Kiwi_Client_Ip_Resolver();
    }

    public function maybe_render_current_request(): bool
    {
        $host = isset($_SERVER['HTTP_HOST']) ? (string) $_SERVER['HTTP_HOST'] : '';
        $request_uri = isset($_SERVER['REQUEST_URI']) ? (string) $_SERVER['REQUEST_URI'] : '/';

        $match = $this->resolve_request($host, $request_uri);

        if (!is_array($match)) {
            return false;
        }

        $service_key = trim((string) ($match['landing_page']['service_key'] ?? ''));
        $service = $service_key !== ''
            ? $this->config->get_nth_service($service_key)
            : null;
        $service = is_array($service) ? $service : [];

        $session_token = $this->resolve_session_token();
        $attribution = null;

        if ($this->tracking_capture_service instanceof Kiwi_Tracking_Capture_Service) {
            $attribution = $this->tracking_capture_service->capture_from_request(
                $match['landing_page'],
                $session_token,
                is_array($_GET) ? $_GET : []
            );
        }

        $primary_cta_href = $this->resolve_primary_cta_href(
            $match['landing_page'],
            $service,
            is_array($attribution) ? $attribution : null
        );
        $landing_page = $this->build_render_landing_page(
            $match['landing_page'],
            $service,
            $primary_cta_href
        );
        $click_to_sms_uri = (string) ($landing_page['cta_href'] ?? '#');
        $user_agent = isset($_SERVER['HTTP_USER_AGENT']) ? (string) $_SERVER['HTTP_USER_AGENT'] : '';
        $session_dimensions = $this->build_session_dimension_context(
            $landing_page,
            $service,
            is_array($_GET) ? $_GET : [],
            isset($_SERVER['HTTP_ACCEPT_LANGUAGE']) ? (string) $_SERVER['HTTP_ACCEPT_LANGUAGE'] : ''
        );
        $device_context = $this->device_context_normalizer->normalize([
            'user_agent' => $user_agent,
        ]);
        $server_context = is_array($_SERVER) ? $_SERVER : [];
        $client_ip_context = $this->resolve_client_ip_context($server_context);

        $this->landing_page_session_repository->insert([
            'landing_key' => $match['landing_key'],
            'service_key' => $match['landing_page']['service_key'] ?? '',
            'provider_key' => $session_dimensions['provider_key'],
            'flow_key' => $session_dimensions['flow_key'],
            'country' => $session_dimensions['country'],
            'pid' => $session_dimensions['pid'],
            'tksource' => $session_dimensions['tksource'],
            'tkzone' => $session_dimensions['tkzone'],
            'browser_language' => $session_dimensions['browser_language'],
            'device_brand' => $device_context['device_brand'],
            'os' => $device_context['os'],
            'os_version' => $device_context['os_version'],
            'browser' => $device_context['browser'],
            'request_host' => $host,
            'request_path' => $match['request_path'],
            'session_token' => $session_token,
            'click_to_sms_uri' => $click_to_sms_uri,
            'referer' => isset($_SERVER['HTTP_REFERER']) ? (string) $_SERVER['HTTP_REFERER'] : '',
            'user_agent' => $user_agent,
            'remote_ip' => $client_ip_context['client_ip'],
            'client_ip_version' => $client_ip_context['client_ip_version'],
            'client_ip_prefix' => $client_ip_context['client_ip_prefix'],
            'query_params' => $_GET,
            'raw_context' => [
                'host' => $host,
                'request_uri' => $request_uri,
                'landing_page' => $landing_page,
                'session_dimensions' => $session_dimensions,
                'device_context' => $device_context,
                'client_ip_resolution' => $this->build_client_ip_resolution_context($server_context, $client_ip_context),
            ],
        ]);

        if (function_exists('status_header')) {
            status_header(200);
        }

        if (function_exists('nocache_headers')) {
            nocache_headers();
        }

        if (!$this->is_filesystem_landing_page($landing_page)) {
            return false;
        }

        $landing_key = $match['landing_key'];
        $this->maybe_record_kpi_click($landing_key, $landing_page);

        return $this->render_filesystem_landing_page($landing_page, $landing_key, $session_token);
    }

    public function resolve_request(string $host, string $request_uri): ?array
    {
        $request_path = $this->normalize_request_path($request_uri);

        foreach ($this->config->get_landing_pages() as $landing_key => $landing_page) {
            if (!is_array($landing_page)) {
                continue;
            }

            if (array_key_exists('active', $landing_page) && $landing_page['active'] === false) {
                continue;
            }

            $backend_path = $this->normalize_request_path((string) ($landing_page['backend_path'] ?? ''));
            $dedicated_path = $this->normalize_request_path((string) ($landing_page['dedicated_path'] ?? '/'));
            $hostnames = array_map('strtolower', array_map('strval', $landing_page['hostnames'] ?? []));
            $normalized_host = strtolower(trim($host));

            if ($backend_path !== '' && $request_path === $backend_path) {
                return [
                    'landing_key' => (string) $landing_key,
                    'landing_page' => $landing_page,
                    'request_path' => $request_path,
                ];
            }

            if (!empty($hostnames) && in_array($normalized_host, $hostnames, true)) {
                if ($request_path === '/' || $request_path === $dedicated_path) {
                    return [
                        'landing_key' => (string) $landing_key,
                        'landing_page' => $landing_page,
                        'request_path' => $request_path,
                    ];
                }
            }
        }

        return null;
    }

    private function is_filesystem_landing_page(array $landing_page): bool
    {
        if ((string) ($landing_page['render_mode'] ?? '') !== 'filesystem') {
            return false;
        }

        $index_path = (string) ($landing_page['index_path'] ?? '');

        return $index_path !== '' && is_file($index_path);
    }

    private function render_filesystem_landing_page(array $landing_page, string $landing_key, string $session_token): bool
    {
        $index_path = (string) ($landing_page['index_path'] ?? '');
        $styles_path = (string) ($landing_page['styles_path'] ?? '');

        if (!is_file($index_path) || !is_readable($index_path)) {
            return false;
        }

        $html = file_get_contents($index_path);

        if (!is_string($html) || $html === '') {
            return false;
        }

        $html = $this->replace_primary_cta_placeholder(
            $html,
            (string) ($landing_page['cta_href'] ?? '#')
        );

        $landing_folder_asset_base_url = $this->plugin_base_url . 'landing-pages/' . rawurlencode($landing_key) . '/';
        $asset_base_url = $this->resolve_filesystem_asset_base_url($landing_page, $landing_key);
        $css_url = $landing_folder_asset_base_url . 'styles.css';
        $html = $this->apply_filesystem_stylesheet($html, $styles_path, $asset_base_url, $css_url);
        $html = $this->replace_local_asset_paths($html, $asset_base_url);
        $html = $this->apply_filesystem_favicon($html, $landing_page, $asset_base_url);

        $html = $this->inject_kpi_tracker_script(
            $html,
            $landing_page,
            $landing_key,
            $session_token
        );

        echo $html;
        exit;
    }

    private function inject_kpi_tracker_script(
        string $html,
        array $landing_page,
        string $landing_key,
        string $session_token
    ): string {
        $session_token = trim($session_token);

        if ($session_token === '') {
            return $html;
        }

        $tracker_payload = [
            'endpoint' => $this->resolve_kpi_event_endpoint(),
            'landingKey' => $landing_key,
            'sessionToken' => $session_token,
            'steps' => $this->resolve_kpi_step_selectors($landing_page),
            'uaTrackingMode' => $this->config->get_landing_ua_tracking_mode(),
            'uaClientHintsEnabled' => $this->config->is_landing_handoff_ua_client_hints_enabled(),
        ];
        $tracker_json = $this->json_for_script($tracker_payload);

        if ($tracker_json === '') {
            return $html;
        }

        $script = "<script>(function(){"
            . "var cfg={$tracker_json};"
            . "if(!cfg||!cfg.endpoint||!cfg.landingKey||!cfg.sessionToken){return;}"
            . "var storagePrefix='kiwi_kpi_sent_'+cfg.landingKey+'_'+cfg.sessionToken+'_';"
            . "function resolvePid(){try{if(typeof window==='undefined'||!window.location||typeof window.location.search!=='string'){return '';}if(typeof URLSearchParams!=='undefined'){var params=new URLSearchParams(window.location.search);var value=params.get('pid')||'';return value||'';}var match=window.location.search.match(/[?&]pid=([^&]+)/i);if(!match||!match[1]){return '';}return decodeURIComponent(match[1].replace(/\\+/g,'%20'));}catch(e){return '';}}"
            . "function resolveClickId(){try{if(typeof window==='undefined'||!window.location||typeof window.location.search!=='string'){return '';}if(typeof URLSearchParams!=='undefined'){var params=new URLSearchParams(window.location.search);var value=params.get('clickid')||params.get('click_id')||'';return value||'';}var match=window.location.search.match(/[?&](?:clickid|click_id)=([^&]+)/i);if(!match||!match[1]){return '';}return decodeURIComponent(match[1].replace(/\\+/g,'%20'));}catch(e){return '';}}"
            . "function resolveSourceParam(name){try{if(typeof window==='undefined'||!window.location||typeof window.location.search!=='string'){return '';}if(typeof URLSearchParams!=='undefined'){var params=new URLSearchParams(window.location.search);var value=params.get(name)||'';return value||'';}var match=window.location.search.match(new RegExp('[?&]'+name+'=([^&]+)','i'));if(!match||!match[1]){return '';}return decodeURIComponent(match[1].replace(/\\+/g,'%20'));}catch(e){return '';}}"
            . "var pid=resolvePid();"
            . "var clickId=resolveClickId();"
            . "var tkSource=resolveSourceParam('tksource');"
            . "var tkZone=resolveSourceParam('tkzone');"
            . "var uaTrackingMode=String(cfg.uaTrackingMode||'onload').toLowerCase();"
            . "if(uaTrackingMode!=='disabled'&&uaTrackingMode!=='onclick'&&uaTrackingMode!=='onload'){uaTrackingMode='onload';}"
            . "var uaClientHintsEnabled=uaTrackingMode!=='disabled'&&!!cfg.uaClientHintsEnabled;"
            . "var uaClientHints=null;"
            . "var uaClientHintsPromise=null;"
            . "function wasSent(key){try{return window.sessionStorage.getItem(storagePrefix+key)==='1';}catch(e){return false;}}"
            . "function markSent(key){try{window.sessionStorage.setItem(storagePrefix+key,'1');}catch(e){}}"
            . "function dispatch(payload){var normalized=payload&&typeof payload==='object'?payload:{};if(pid){normalized.pid=pid;}if(clickId){normalized.click_id=clickId;}if(tkSource){normalized.tksource=tkSource;}if(tkZone){normalized.tkzone=tkZone;}var body=JSON.stringify(normalized);var delivered=false;"
            . "function beacon(){try{if(typeof navigator!=='undefined'&&navigator.sendBeacon){delivered=navigator.sendBeacon(cfg.endpoint,new Blob([body],{type:'application/json'}));}}catch(e){}}"
            . "try{if(typeof fetch==='function'){fetch(cfg.endpoint,{method:'POST',headers:{'Content-Type':'application/json'},credentials:'same-origin',keepalive:true,body:body}).catch(function(){beacon();});return;}}catch(e){}"
            . "beacon();}"
            . "function sendStep(step,eventValue){if(!step||wasSent('step_'+step)){return;}"
            . "dispatch({landing_key:cfg.landingKey,session_token:cfg.sessionToken,step:step,event_value:eventValue||''});"
            . "markSent('step_'+step);}"
            . "function shouldAttachUaToEngagement(eventType){if(!uaClientHintsEnabled){return false;}if(eventType==='page_loaded'){return uaTrackingMode==='onload';}if(eventType==='cta_click'){return uaTrackingMode==='onclick'||uaTrackingMode==='onload';}return false;}"
            . "function dispatchEngagement(payload,onceKey){dispatch(payload);if(onceKey){markSent('eng_'+onceKey);}}"
            . "function sendEngagement(eventType,eventValue,onceKey,ctaStep){if(!eventType){return;}"
            . "if(onceKey&&wasSent('eng_'+onceKey)){return;}"
            . "var payload={landing_key:cfg.landingKey,session_token:cfg.sessionToken,event_type:eventType,event_value:eventValue||''};"
            . "if(eventType==='cta_click'&&ctaStep){payload.cta_step=ctaStep;}"
            . "if(shouldAttachUaToEngagement(eventType)){var hintPromise=collectUaClientHints();if(hintPromise&&typeof hintPromise.then==='function'){hintPromise.then(function(){var uaPayload=getUaClientHintPayload();for(var key in uaPayload){if(Object.prototype.hasOwnProperty.call(uaPayload,key)){payload[key]=uaPayload[key];}}dispatchEngagement(payload,onceKey);});return;}var uaPayload=getUaClientHintPayload();for(var key in uaPayload){if(Object.prototype.hasOwnProperty.call(uaPayload,key)){payload[key]=uaPayload[key];}}}"
            . "dispatchEngagement(payload,onceKey);}"
            . "function nowMs(){return(new Date()).getTime();}"
            . "function makeHandoffId(){return'hof_'+nowMs().toString(36)+'_'+Math.random().toString(36).slice(2,10);}"
            . "function decodeValue(value){try{return decodeURIComponent(String(value||'').replace(/\\+/g,'%20'));}catch(e){return String(value||'');}}"
            . "function parseSmsHref(href){href=String(href||'');var colon=href.indexOf(':');if(colon<1){return null;}var scheme=href.slice(0,colon).toLowerCase();if(scheme!=='sms'&&scheme!=='smsto'){return null;}var rest=href.slice(colon+1).replace(/^\\/\\//,'');var queryIndex=rest.indexOf('?');var target=queryIndex>=0?rest.slice(0,queryIndex):rest;target=target.split(';')[0];var query=queryIndex>=0?rest.slice(queryIndex+1):'';var body='';if(query){var pairs=query.split('&');for(var i=0;i<pairs.length;i++){var parts=pairs[i].split('=');if(parts[0]&&parts[0].toLowerCase()==='body'){body=decodeValue(parts.slice(1).join('='));break;}}}return{href_scheme:scheme,sms_recipient:decodeValue(target),sms_body_present:body!=='',sms_body_has_transaction:/\\btxn_[A-Za-z0-9_-]{8,120}\\b/.test(body)};}"
            . "function formatUaBrands(list){try{if(!list||!list.length){return '';}var out=[];for(var i=0;i<list.length;i++){var item=list[i]||{};var brand=String(item.brand||'').replace(/[|,]/g,' ').slice(0,80);var version=String(item.version||'').replace(/[|,]/g,' ').slice(0,40);if(brand||version){out.push((brand+' '+version).replace(/\\s+/g,' ').trim());}}return out.join(', ').slice(0,1000);}catch(e){return '';}}"
            . "function getUaClientHintPayload(){var data={ua_ch_supported:0,ua_ch_mobile:0,ua_ch_platform:'',ua_ch_platform_version:'',ua_ch_model:'',ua_ch_brands:'',ua_ch_full_version_list:''};try{if(!uaClientHintsEnabled||typeof navigator==='undefined'||!navigator.userAgentData){return data;}var ua=navigator.userAgentData;data.ua_ch_supported=1;data.ua_ch_mobile=ua.mobile?1:0;data.ua_ch_platform=String(ua.platform||'').slice(0,50);data.ua_ch_brands=formatUaBrands(ua.brands||[]);if(uaClientHints){data.ua_ch_platform_version=String(uaClientHints.platformVersion||'').slice(0,50);data.ua_ch_model=String(uaClientHints.model||'').slice(0,191);data.ua_ch_full_version_list=formatUaBrands(uaClientHints.fullVersionList||[]);}}catch(e){}return data;}"
            . "function collectUaClientHints(){try{if(!uaClientHintsEnabled||typeof navigator==='undefined'||!navigator.userAgentData){return null;}if(uaClientHintsPromise){return uaClientHintsPromise;}var ua=navigator.userAgentData;if(typeof ua.getHighEntropyValues!=='function'){return null;}uaClientHintsPromise=ua.getHighEntropyValues(['model','platformVersion','fullVersionList']).then(function(values){uaClientHints=values||{};return uaClientHints;}).catch(function(){return null;});return uaClientHintsPromise;}catch(e){return null;}}"
            . "function sendHandoff(eventType,state,elapsed){var payload={landing_key:cfg.landingKey,session_token:cfg.sessionToken,event_type:eventType,event_value:state.details.href_scheme+':'+state.details.sms_recipient,handoff_id:state.id,href_scheme:state.details.href_scheme,sms_recipient:state.details.sms_recipient,sms_body_present:state.details.sms_body_present?1:0,sms_body_has_transaction:state.details.sms_body_has_transaction?1:0,elapsed_ms:Math.max(0,Math.round(elapsed||0)),visibility_state:(typeof document!=='undefined'&&document.visibilityState)||''};var uaPayload=getUaClientHintPayload();for(var key in uaPayload){if(Object.prototype.hasOwnProperty.call(uaPayload,key)){payload[key]=uaPayload[key];}}dispatch(payload);}"
            . "function trackSmsHandoff(node){var href=node&&node.getAttribute?node.getAttribute('href'):'';var details=parseSmsHref(href);if(!details){return;}collectUaClientHints();var state={id:makeHandoffId(),details:details,startedAt:nowMs(),hidden:false,returned:false};var noHideTimer=null;var cleanupTimer=null;function elapsed(){return Math.max(0,nowMs()-state.startedAt);}function cleanup(){try{document.removeEventListener('visibilitychange',onVisibility);}catch(e){}try{window.removeEventListener('pagehide',onPageHide);}catch(e){}try{window.removeEventListener('pageshow',onPageShow);}catch(e){}try{window.removeEventListener('focus',onFocus);}catch(e){}if(noHideTimer){clearTimeout(noHideTimer);}if(cleanupTimer){clearTimeout(cleanupTimer);}}function markHidden(){if(state.hidden){return;}state.hidden=true;sendHandoff('sms_handoff_hidden',state,elapsed());}function markReturned(){if(!state.hidden||state.returned){return;}state.returned=true;sendHandoff('sms_handoff_returned',state,elapsed());cleanup();}function onVisibility(){if(document.visibilityState==='hidden'){markHidden();}else{markReturned();}}function onPageHide(){markHidden();}function onPageShow(){markReturned();}function onFocus(){markReturned();}sendHandoff('sms_handoff_attempted',state,0);try{document.addEventListener('visibilitychange',onVisibility);}catch(e){}try{window.addEventListener('pagehide',onPageHide);}catch(e){}try{window.addEventListener('pageshow',onPageShow);}catch(e){}try{window.addEventListener('focus',onFocus);}catch(e){}noHideTimer=setTimeout(function(){if(!state.hidden){sendHandoff('sms_handoff_no_hide',state,elapsed());cleanup();}},3000);cleanupTimer=setTimeout(function(){cleanup();},120000);}"
            . "function bind(step,selector){if(!selector){return;}var nodes=[];"
            . "try{nodes=document.querySelectorAll(selector);}catch(e){return;}"
            . "if(!nodes||!nodes.length){return;}"
            . "for(var i=0;i<nodes.length;i++){nodes[i].addEventListener('pointerdown',function(){collectUaClientHints();},{passive:true});nodes[i].addEventListener('touchstart',function(){collectUaClientHints();},{passive:true});nodes[i].addEventListener('mousedown',function(){collectUaClientHints();},{passive:true});nodes[i].addEventListener('click',function(){sendStep(step,selector);sendEngagement('cta_click',step+':'+selector,'',step);trackSmsHandoff(this);},{passive:true});}}"
            . "for(var step in cfg.steps){if(Object.prototype.hasOwnProperty.call(cfg.steps,step)){bind(step,cfg.steps[step]);}}"
            . "function trackPageLoaded(){sendEngagement('page_loaded','','page_loaded');}"
            . "if(typeof document!=='undefined'&&document.readyState==='complete'){trackPageLoaded();}"
            . "else if(typeof window!=='undefined'&&window.addEventListener){window.addEventListener('load',trackPageLoaded,{once:true});}"
            . "})();</script>";

        if (stripos($html, '</body>') !== false) {
            return preg_replace('/<\/body>/i', $script . "\n</body>", $html, 1) ?? $html;
        }

        return $html . "\n" . $script;
    }

    private function resolve_kpi_event_endpoint(): string
    {
        if (function_exists('rest_url')) {
            $endpoint = (string) rest_url('kiwi-backend/v1/landing-kpi/event');
            $path = parse_url($endpoint, PHP_URL_PATH);

            if (is_string($path) && trim($path) !== '') {
                $query = parse_url($endpoint, PHP_URL_QUERY);

                return $path . (is_string($query) && $query !== '' ? '?' . $query : '');
            }
        }

        return '/wp-json/kiwi-backend/v1/landing-kpi/event';
    }

    private function resolve_kpi_step_selectors(array $landing_page): array
    {
        $steps = [];
        $configured_steps = $landing_page['kpi_cta_steps'] ?? null;

        if (is_array($configured_steps)) {
            foreach ($configured_steps as $step => $selector) {
                $step_key = strtolower(trim((string) $step));

                if (!in_array($step_key, ['cta1', 'cta2', 'cta3'], true)) {
                    continue;
                }

                $normalized_selector = $this->normalize_kpi_selector((string) $selector);

                if ($normalized_selector === '') {
                    continue;
                }

                $steps[$step_key] = $normalized_selector;
            }
        }

        if (empty($steps)) {
            $steps['cta1'] = '.cta';
        }

        return $steps;
    }

    private function normalize_kpi_selector(string $selector): string
    {
        $selector = trim($selector);

        if ($selector === '') {
            return '';
        }

        if (preg_match('/^class\s*=\s*["\']([^"\']+)["\']$/i', $selector, $matches) === 1) {
            $classes = preg_split('/\s+/', trim((string) ($matches[1] ?? '')));
            $classes = array_values(array_filter(array_map(static function ($value): string {
                return trim((string) $value);
            }, is_array($classes) ? $classes : [])));

            if (empty($classes)) {
                return '';
            }

            return '.' . implode('.', $classes);
        }

        if (preg_match('/^[A-Za-z0-9_-]+$/', $selector) === 1) {
            return '.' . $selector;
        }

        if (preg_match('/^[A-Za-z0-9_-]+(?:\s+[A-Za-z0-9_-]+)+$/', $selector) === 1) {
            $classes = preg_split('/\s+/', $selector);
            $classes = array_values(array_filter(array_map(static function ($value): string {
                return trim((string) $value);
            }, is_array($classes) ? $classes : [])));

            if (empty($classes)) {
                return '';
            }

            return '.' . implode('.', $classes);
        }

        return $selector;
    }

    private function json_for_script(array $payload): string
    {
        $encoded = function_exists('wp_json_encode')
            ? wp_json_encode($payload)
            : json_encode($payload);

        if (!is_string($encoded) || trim($encoded) === '') {
            return '';
        }

        return str_replace('</', '<\/', $encoded);
    }

    private function build_session_dimension_context(
        array $landing_page,
        array $service,
        array $query_params,
        string $accept_language
    ): array {
        return [
            'provider_key' => $this->sanitize_dimension_key((string) ($landing_page['provider'] ?? ''), 50),
            'flow_key' => $this->sanitize_dimension_key((string) ($landing_page['flow'] ?? ''), 50),
            'country' => $this->resolve_session_country($landing_page, $service),
            'pid' => $this->resolve_query_source_dimension($query_params, 'pid'),
            'tksource' => $this->resolve_query_source_dimension($query_params, 'tksource'),
            'tkzone' => $this->resolve_query_source_dimension($query_params, 'tkzone'),
            'browser_language' => $this->normalize_accept_language($accept_language),
        ];
    }

    private function resolve_session_country(array $landing_page, array $service): string
    {
        foreach ([$landing_page['country'] ?? '', $service['country'] ?? ''] as $candidate) {
            $country = strtoupper(trim((string) $candidate));
            $country = preg_replace('/[^A-Z0-9]/', '', $country);
            $country = is_string($country) ? substr($country, 0, 10) : '';

            if ($country !== '') {
                return $country;
            }
        }

        return '';
    }

    private function resolve_query_source_dimension(array $query_params, string $name): string
    {
        $name = strtolower($name);

        foreach ($query_params as $key => $value) {
            if (strtolower((string) $key) !== $name || is_array($value)) {
                continue;
            }

            $dimension = $this->sanitize_dimension_key((string) $value, 191);

            if ($dimension !== '') {
                return $dimension;
            }
        }

        return '';
    }

    private function sanitize_dimension_key(string $value, int $max_length): string
    {
        $value = trim($value);

        if ($value === '') {
            return '';
        }

        $value = preg_replace('/[^A-Za-z0-9._~:-]/', '', $value);
        $value = is_string($value) ? $value : '';

        return substr($value, 0, max(1, $max_length));
    }

    private function normalize_accept_language(string $accept_language): string
    {
        $accept_language = trim($accept_language);

        if ($accept_language === '') {
            return '(unknown)';
        }

        $parts = preg_split('/,/', $accept_language);
        $parts = is_array($parts) ? $parts : [];

        foreach ($parts as $part) {
            $tag = trim((string) preg_replace('/;.*/', '', (string) $part));

            if (preg_match('/^([A-Za-z]{2,3})(?:-[A-Za-z0-9]{2,8})*$/', $tag, $matches) !== 1) {
                continue;
            }

            return strtolower((string) ($matches[1] ?? ''));
        }

        return '(unknown)';
    }

    private function resolve_client_ip_context(array $server): array
    {
        return $this->client_ip_resolver->resolve(
            $server,
            $this->config->get_trusted_proxy_cidrs()
        );
    }

    private function build_client_ip_resolution_context(array $server, array $client_ip_context): array
    {
        $context = [
            'source' => (string) ($client_ip_context['source'] ?? ''),
            'peer_trusted' => (bool) ($client_ip_context['peer_trusted'] ?? false),
        ];

        if (!$this->config->is_client_ip_resolution_debug_enabled()) {
            return $context;
        }

        return array_merge(
            $context,
            $this->client_ip_resolver->build_debug_context(
                $server,
                $this->config->get_trusted_proxy_cidrs()
            )
        );
    }

    private function maybe_record_kpi_click(string $landing_key, array $landing_page): void
    {
        if (!$this->landing_kpi_service instanceof Kiwi_Landing_Kpi_Service) {
            return;
        }

        $this->landing_kpi_service->increment_click($landing_key, [
            'service_key' => (string) ($landing_page['service_key'] ?? ''),
            'provider_key' => (string) ($landing_page['provider'] ?? ''),
            'flow_key' => (string) ($landing_page['flow'] ?? ''),
        ]);
    }

    private function replace_stylesheet_href(string $html, string $css_url): string
    {
        $escaped_css_url = htmlspecialchars($css_url, ENT_QUOTES, 'UTF-8');
        $pattern = '/(<link\b[^>]*href=["\'])(\.\/)?styles\.css(["\'][^>]*>)/i';
        $count = 0;
        $html = preg_replace($pattern, '$1' . $escaped_css_url . '$3', $html, 1, $count);
        $html = is_string($html) ? $html : '';

        if ($count > 0) {
            return $html;
        }

        $stylesheet_link = '<link rel="stylesheet" href="' . $escaped_css_url . '">';

        if (stripos($html, '</head>') !== false) {
            return preg_replace('/<\/head>/i', $stylesheet_link . "\n</head>", $html, 1) ?? $html;
        }

        return $stylesheet_link . "\n" . $html;
    }

    private function apply_filesystem_stylesheet(
        string $html,
        string $styles_path,
        string $asset_base_url,
        string $css_url
    ): string {
        $css_content = $this->read_filesystem_stylesheet($styles_path);

        if ($css_content === null) {
            return $this->replace_stylesheet_href($html, $css_url);
        }

        $css_content = $this->replace_local_css_asset_paths($css_content, $asset_base_url);
        $html = $this->remove_stylesheet_href($html);

        return $this->inject_inline_styles($html, $css_content);
    }

    private function read_filesystem_stylesheet(string $styles_path): ?string
    {
        if (!is_file($styles_path) || !is_readable($styles_path)) {
            return null;
        }

        $css_content = file_get_contents($styles_path);

        if (!is_string($css_content) || trim($css_content) === '') {
            return null;
        }

        return $css_content;
    }

    private function remove_stylesheet_href(string $html): string
    {
        $pattern = '/<link\b(?=[^>]*\brel=["\'][^"\']*\bstylesheet\b[^"\']*["\'])(?=[^>]*\bhref=["\'](?:[^"\']*\/|\.\/)?styles\.css(?:\?[^"\']*)?["\'])[^>]*>\s*/i';
        $html = preg_replace($pattern, '', $html);

        return is_string($html) ? $html : '';
    }

    private function resolve_filesystem_asset_base_url(array $landing_page, string $landing_key): string
    {
        $configured_asset_base_url = trim((string) ($landing_page['asset_base_url'] ?? ''));

        if ($configured_asset_base_url !== '') {
            return rtrim($configured_asset_base_url, '/\\') . '/';
        }

        return self::DEFAULT_FILESYSTEM_ASSET_BASE_URL;
    }

    private function apply_filesystem_favicon(string $html, array $landing_page, string $asset_base_url): string
    {
        $favicon = $landing_page['favicon'] ?? '';

        if (!is_string($favicon) || $favicon === '') {
            return $html;
        }

        $url = htmlspecialchars($this->build_local_asset_url($asset_base_url, $favicon), ENT_QUOTES, 'UTF-8');
        $link = '<link rel="icon" type="image/png" href="' . $url . '">';

        return preg_replace_callback('/<\/head\s*>/i', static function (array $matches) use ($link): string {
            return $link . "\n" . $matches[0];
        }, $html, 1) ?? $html;
    }

    private function replace_local_asset_paths(string $html, string $asset_base_url): string
    {
        $asset_base_url = rtrim($asset_base_url, '/\\') . '/';

        $pattern = '/(<(?:img|source|video|audio|script|a|link)\b[^>]*\b(?:src|href)=["\'])\.\/([^"\']+)(["\'][^>]*>)/i';
        $rewritten_html = preg_replace_callback(
            $pattern,
            function (array $matches) use ($asset_base_url): string {
                $relative_path = trim((string) ($matches[2] ?? ''));

                if ($relative_path === '' || strtolower($relative_path) === 'styles.css') {
                    return (string) ($matches[0] ?? '');
                }

                return (string) ($matches[1] ?? '')
                    . htmlspecialchars($this->build_local_asset_url($asset_base_url, $relative_path), ENT_QUOTES, 'UTF-8')
                    . (string) ($matches[3] ?? '');
            },
            $html
        );

        $html = is_string($rewritten_html) ? $rewritten_html : $html;
        $rewritten_html = preg_replace_callback(
            '/\b(srcset|imagesrcset)=(["\'])(.*?)\2/is',
            function (array $matches) use ($asset_base_url): string {
                $attribute_name = (string) ($matches[1] ?? '');
                $quote = (string) ($matches[2] ?? '"');
                $candidate_list = (string) ($matches[3] ?? '');

                return $attribute_name
                    . '='
                    . $quote
                    . $this->replace_local_srcset_candidates($candidate_list, $asset_base_url, [$this, 'escape_html_attribute'])
                    . $quote;
            },
            $html
        );

        return is_string($rewritten_html) ? $rewritten_html : $html;
    }

    private function build_local_asset_url(string $asset_base_url, string $relative_path): string
    {
        $asset_base_url = rtrim($asset_base_url, '/\\') . '/';
        $normalized_path = str_replace('\\', '/', trim($relative_path));
        $normalized_path = ltrim($normalized_path, '/');
        $segments = array_values(array_filter(explode('/', $normalized_path), static function (string $segment): bool {
            return $segment !== '';
        }));
        $encoded_segments = array_map('rawurlencode', $segments);

        return $asset_base_url . implode('/', $encoded_segments);
    }

    private function replace_local_srcset_candidates(string $candidate_list, string $asset_base_url, callable $escape_callback): string
    {
        $rewritten_candidates = preg_replace_callback(
            '/(^|,)(\s*)\.\/([^\s,]+)/',
            function (array $matches) use ($asset_base_url, $escape_callback): string {
                $relative_path = (string) ($matches[3] ?? '');

                if ($relative_path === '') {
                    return (string) ($matches[0] ?? '');
                }

                return (string) ($matches[1] ?? '')
                    . (string) ($matches[2] ?? '')
                    . call_user_func($escape_callback, $this->build_local_asset_url($asset_base_url, $relative_path));
            },
            $candidate_list
        );

        return is_string($rewritten_candidates) ? $rewritten_candidates : $candidate_list;
    }

    private function escape_html_attribute(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }

    private function replace_local_css_asset_paths(string $css, string $asset_base_url): string
    {
        $asset_base_url = rtrim($asset_base_url, '/\\') . '/';
        $pattern = '/url\(\s*([\'"]?)\.\/([^\'"\)]+)\1\s*\)/i';
        $rewritten_css = preg_replace_callback(
            $pattern,
            function (array $matches) use ($asset_base_url): string {
                $quote = (string) ($matches[1] ?? '');
                $relative_path = trim((string) ($matches[2] ?? ''));

                if ($relative_path === '') {
                    return (string) ($matches[0] ?? '');
                }

                $normalized_path = str_replace('\\', '/', $relative_path);
                $normalized_path = ltrim($normalized_path, '/');
                $segments = array_values(array_filter(explode('/', $normalized_path), static function (string $segment): bool {
                    return $segment !== '';
                }));
                $encoded_segments = array_map('rawurlencode', $segments);
                $encoded_path = implode('/', $encoded_segments);

                return 'url(' . $quote . $asset_base_url . $encoded_path . $quote . ')';
            },
            $css
        );

        return is_string($rewritten_css) ? $rewritten_css : $css;
    }

    private function inject_inline_styles(string $html, string $css_content): string
    {
        $style_block = "<style>\n" . $css_content . "\n</style>";

        if (stripos($html, '</head>') !== false) {
            return preg_replace('/<\/head>/i', $style_block . "\n</head>", $html, 1) ?? $html;
        }

        return $style_block . "\n" . $html;
    }

    private function replace_primary_cta_placeholder(string $html, string $cta_href): string
    {
        if (strpos($html, self::PRIMARY_CTA_PLACEHOLDER) === false) {
            return $html;
        }

        return str_replace(
            self::PRIMARY_CTA_PLACEHOLDER,
            htmlspecialchars($cta_href, ENT_QUOTES, 'UTF-8'),
            $html
        );
    }

    private function build_render_landing_page(array $landing_page, array $service, string $primary_cta_href = ''): array
    {
        $shortcode = trim((string) ($landing_page['shortcode'] ?? ($service['shortcode'] ?? '')));
        $keyword = trim((string) ($landing_page['keyword'] ?? ($service['keyword'] ?? '')));
        $price_label = trim((string) ($landing_page['price_label'] ?? ($service['landing_price_label'] ?? '')));
        $cta_href = trim($primary_cta_href);

        if ($cta_href === '') {
            $cta_href = trim((string) ($landing_page['cta_href'] ?? ''));
        }

        if ($cta_href === '') {
            $cta_href = $this->build_click_to_sms_uri($shortcode, $keyword);
        }

        if (!array_key_exists('price_info', $landing_page) || trim(strip_tags((string) $landing_page['price_info'])) === '') {
            $landing_page['price_info'] = $this->build_default_price_info(
                (string) ($landing_page['keyword_display'] ?? $keyword),
                (string) ($landing_page['shortcode_display'] ?? $shortcode),
                $price_label
            );
        }

        $landing_page['shortcode'] = $shortcode;
        $landing_page['keyword'] = $keyword;
        $landing_page['price_label'] = $price_label;
        $landing_page['cta_href'] = $cta_href;

        return $landing_page;
    }

    private function resolve_primary_cta_href(array $landing_page, array $service, ?array $attribution): string
    {
        if ($this->primary_cta_resolver instanceof Kiwi_Landing_Primary_Cta_Resolver) {
            return $this->primary_cta_resolver->resolve($landing_page, $service, $attribution);
        }

        return trim((string) ($landing_page['cta_href'] ?? ''));
    }

    private function build_click_to_sms_uri(string $shortcode, string $keyword): string
    {
        $shortcode = trim($shortcode);
        $keyword = trim($keyword);

        if ($shortcode === '' || $keyword === '') {
            return '#';
        }

        return 'sms:' . $shortcode . '?body=' . rawurlencode($keyword);
    }

    private function build_default_price_info(string $keyword, string $shortcode, string $price_label): string
    {
        $parts = [];
        $keyword = trim($keyword);
        $shortcode = trim($shortcode);
        $price_label = trim($price_label);

        if ($keyword !== '' && $shortcode !== '') {
            $parts[] = 'Activer en envoyant ' . $keyword . ' au ' . $shortcode;
        }

        if ($price_label !== '') {
            $parts[] = $price_label;
        }

        return implode(' <br> ', $parts);
    }

    private function normalize_request_path(string $request_uri): string
    {
        $path = parse_url($request_uri, PHP_URL_PATH);
        $path = is_string($path) ? trim($path) : '';

        if ($path === '') {
            return '/';
        }

        $path = '/' . trim($path, '/');

        return $path === '//' ? '/' : $path;
    }

    private function resolve_session_token(): string
    {
        if (!empty($_COOKIE['kiwi_landing_session'])) {
            return (string) $_COOKIE['kiwi_landing_session'];
        }

        $token = function_exists('wp_generate_uuid4')
            ? wp_generate_uuid4()
            : md5(uniqid('', true));

        if (!headers_sent()) {
            $day_in_seconds = defined('DAY_IN_SECONDS') ? DAY_IN_SECONDS : 86400;

            setcookie('kiwi_landing_session', $token, [
                'expires' => time() + $day_in_seconds,
                'path' => '/',
                'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
                'httponly' => false,
                'samesite' => 'Lax',
            ]);
        }

        return $token;
    }
}
