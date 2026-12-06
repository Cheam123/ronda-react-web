<?php

/*
|--------------------------------------------------------------------------
| Field operations settings
|--------------------------------------------------------------------------
| Tunables for the at-risk check, suggestions and the AI features. Every value can be overridden from .env.
*/

return [

    /* Currency prefix for order values. */
    'currency' => env('APP_CURRENCY', 'RM'),

    /*
     | Who starts the timed jobs (daily digest, risk check, clean-ups).
     | "cron": Laravel's scheduler, run every minute from the server's crontab.
     | "eventbridge": Amazon EventBridge Scheduler puts a message on the SQS
     | queue at each time and the queue worker runs the command
     | (App\Queue\ScheduledCommand); the server's scheduler then leaves those
     | commands alone, so none runs twice. `php artisan eventbridge:schedules`
     | prints the schedules to create.
     */
    'schedule_source' => env('SCHEDULE_SOURCE', 'cron'),

    /*
     | The Morning Round-Up. With `email` on, the scheduled digest:daily run
     | also emails it to every active manager and admin (through the queue,
     | sent by Amazon SES on the server). Regenerating from the dashboard
     | never emails.
     */
    'digest' => [
        'email' => (bool) env('DIGEST_EMAIL', false),
    ],

    /*
     | A New / In Progress task is "at risk" when it is not overdue yet but
     | is due within `hours`, or has used up `elapsed` of its start -> due
     | window. See App\Services\TaskRisk.
     */
    'risk' => [
        'hours'   => (float) env('TASK_RISK_HOURS', 24),
        'elapsed' => (float) env('TASK_RISK_ELAPSED', 0.75),
    ],

    /*
     | What suggestions are built from: who an outlet serves, and what is
     | around it. Drinks are tagged with the same customer groups.
     */
    'recommendation' => [
        // The 7 customer groups, keyed by area kind. Drinks are tagged with
        // them, and a rep can pick an outlet's main customers from them.
        'customer_groups' => [
            'university'  => 'Students',
            'office'      => 'Office workers',
            'residential' => 'Residents and families',
            'tourist'     => 'Tourists',
            'retail'      => 'Shoppers',
            'transit'     => 'Commuters',
            'industrial'  => 'Factory and warehouse workers',
            'recreation'  => 'Gym-goers and park visitors',
        ],

        // Product suggestions: which catalogue products fit an outlet, and why.
        // These are version 1 of the settings. An admin changes them on
        // Admin > Products > Suggestion settings, and every save there is a
        // new version (App\Models\SuggestionVersion). The weights are the
        // author's starting values, not tested ones.
        'products' => [
            // How many suggestions show before "Show more", and the lowest fit score.
            'limit'     => (int) env('SUGGESTION_LIMIT', 5),
            'min_score' => (float) env('SUGGESTION_MIN_SCORE', 0.5),
            // A fit from this score up is "Strong", below it "Possible".
            'strong_score' => 0.8,
            // The known parts of a fit must carry at least this share of the
            // group's weights: the outlet type alone suggests nothing.
            'min_coverage' => 0.45,
            // Consumables suit nearly every outlet, so the first list shows
            // at most this many; the rest wait under "Show more".
            'top_consumables' => 1,
            // Each product category belongs to a group, and each group weighs
            // the parts of the fit its own way. A category not listed goes by
            // what the product is: an ingredient of a drink, a consumable (it
            // names the menus it suits), or food.
            'category_groups' => [
                'Coffee Beans'       => 'drink',
                'Dairy & Alt'        => 'drink',
                'Syrups & Sauces'    => 'drink',
                'Syrups'             => 'drink',
                'Tea & Powders'      => 'drink',
                'Beverages'          => 'drink',
                'Bar & Mixers'       => 'drink',
                'Bakery Ingredients' => 'food',
                'Kitchen Staples'    => 'food',
                'Frozen & Protein'   => 'food',
                'Consumables'        => 'consumable',
            ],
            'weights' => [
                'drink'      => ['type' => 20, 'menu' => 30, 'customers' => 15, 'price' => 15, 'needs' => 10, 'area' => 10],
                'food'       => ['type' => 25, 'menu' => 30, 'customers' => 10, 'price' => 15, 'needs' => 10, 'area' => 10],
                // Offices, transit and universities around an outlet point to takeaway.
                'consumable' => ['type' => 30, 'menu' => 30, 'customers' => 10, 'price' => 10, 'needs' => 5, 'area' => 15],
            ],
            // An order for the product this many days after it was pitched counts as bought because of it.
            'window_days' => (int) env('SUGGESTION_WINDOW_DAYS', 30),
            // "What needs improvement" looks at a product once it has been
            // pitched this often, and flags a reason given for this share of
            // its turn-downs or more.
            'flags' => ['min_pitches' => 5, 'reason_share' => 0.4],
            // Not interested / Already using keeps a product off an outlet's list this long.
            'hide_days'   => (int) env('SUGGESTION_HIDE_DAYS', 90),
            // A product ordered within this many days counts as "already buys" and isn't suggested.
            'bought_days' => (int) env('SUGGESTION_BOUGHT_DAYS', 180),
        ],

        // Menu scans: how a read menu is read and matched to the drinks list.
        'menu' => [
            // The middle drink price on a menu, or the rep's typical drink
            // price, in RM. Below the first is budget, above the second is
            // premium, between is mid-range.
            // These are the author's estimates for the Klang Valley.
            'price_levels' => ['budget_below' => 8, 'premium_above' => 14],
            // Who reads menu photos: "textract" (Amazon Textract on the server,
            // paid) or "phone" (Google ML Kit on the phone, free and offline).
            // With textract and its key set, every menu photo is read here,
            // from the phone or uploaded on the web; the phone's own reading is
            // used only if Textract fails. Without the key the phone reads.
            'reader' => env('MENU_READER', 'textract'),
            'textract' => [
                // An IAM user's access key allowed only textract:AnalyzeDocument.
                // Textract takes no API key of its own. Its own names, so the
                // server's AWS_ACCESS_KEY_ID (S3) stays separate.
                'key'    => env('TEXTRACT_KEY', env('AWS_ACCESS_KEY_ID')),
                'secret' => env('TEXTRACT_SECRET', env('AWS_SECRET_ACCESS_KEY')),
                'region' => env('TEXTRACT_REGION', 'ap-southeast-1'),
                // Photos read per calendar month at most, to protect the credits
                // (about USD 4 per 1,000 photos with the layout feature).
                'monthly_photos' => (int) env('TEXTRACT_MONTHLY_PHOTOS', 300),
            ],
            // Words on a menu that don't identify a drink.
            'ignored_words' => [
                'hot', 'iced', 'ice', 'cold', 'regular', 'large', 'small', 'medium',
                'panas', 'ais', 'sejuk', 'kosong', 'cup', 'and', 'with', 'the', 'of',
            ],
        ],

        'area' => [
            // An area type with at least `present_share` of the weighted places
            // around an outlet is Present, from `some_share` Some presence.
            'present_share' => 0.25,
            'some_share'    => 0.10,
            // Each place counts e^(-distance / decay_metres): 200 m away counts
            // 0.67, 1 km away 0.14. Seeded places have no distance and count 1.
            'decay_metres'  => 500,
            // How many of the nearest places are kept to show on the outlet.
            'places_kept'   => 30,

            // Live nearby places within `radius` metres from Amazon Location
            // Service, the only live source. On once AREA_AMAZON_KEY is set;
            // without it, or when Amazon can't be reached, the seeded list
            // answers. It sends outlet coordinates to Amazon.
            'live' => [
                'enabled' => (bool) env('AREA_LIVE_LOOKUP', true),
                'radius'  => (int) env('AREA_LIVE_RADIUS', 1000),
                // No timed refresh: places are looked up only when someone adds
                // an outlet or moves its pin (every lookup is paid for).
            ],

            // Amazon Location Service. The key is an
            // Amazon Location API key allowed only geo-places:SearchNearby. The
            // results are stored, so each request is charged at the Stored price
            // ($4 per 1,000 in Singapore, November 2026): 4 to 12 an outlet.
            'amazon' => [
                'key'       => env('AREA_AMAZON_KEY'),
                // Singapore and Malaysia use GrabMaps data; Singapore needs no opt-in.
                'region'    => env('AREA_AMAZON_REGION', 'ap-southeast-1'),
                'timeout'   => (int) env('AREA_AMAZON_TIMEOUT', 20),
                // Pages of 100 places for each of the 4 groups of categories.
                'max_pages' => (int) env('AREA_AMAZON_MAX_PAGES', 3),
            ],

            // Nearby place category => the area type it points to.
            'place_categories' => [
                'office_building' => 'office',
                'bank'            => 'office',
                'apartment'       => 'residential',
                'school'          => 'residential',
                'university'      => 'university',
                'college'         => 'university',
                'hostel'          => 'university',
                'hotel'           => 'tourist',
                'attraction'      => 'tourist',
                'factory'         => 'industrial',
                'warehouse'       => 'industrial',
                'mall'            => 'retail',
                'shop'            => 'retail',
                'shop_lot'        => 'retail',
                'market'          => 'retail',
                'train_station'   => 'transit',
                'bus_station'     => 'transit',
                'gym'             => 'recreation',
                'park'            => 'recreation',
                'cinema'          => 'recreation',
            ],

            // Places that sell food and drink: counted as competition, never
            // an area type, so they don't swamp the rest of the shares.
            'competitor_categories' => ['cafe', 'restaurant', 'fast_food'],

            // Area type => its name on the outlet page.
            'area_labels' => [
                'university'  => 'University',
                'residential' => 'Residential',
                'retail'      => 'Commercial',
                'office'      => 'Office',
                'tourist'     => 'Tourist',
                'transit'     => 'Transport',
                'industrial'  => 'Industrial',
                'recreation'  => 'Recreation',
            ],

            // Place category => how a person reads it.
            'place_labels' => [
                'university'      => 'University',
                'college'         => 'College',
                'hostel'          => 'Student hostel',
                'school'          => 'School',
                'apartment'       => 'Apartments',
                'office_building' => 'Office building',
                'bank'            => 'Bank',
                'hotel'           => 'Hotel',
                'attraction'      => 'Attraction',
                'factory'         => 'Factory',
                'warehouse'       => 'Warehouse',
                'mall'            => 'Shopping mall',
                'shop'            => 'Shop',
                'shop_lot'        => 'Shop lot',
                'market'          => 'Market',
                'train_station'   => 'Train station',
                'bus_station'     => 'Bus station',
                'gym'             => 'Gym or sports centre',
                'park'            => 'Park',
                'cinema'          => 'Cinema',
                'cafe'            => 'Café',
                'restaurant'      => 'Restaurant',
                'fast_food'       => 'Fast food',
            ],
        ],
    ],

    /*
     | The outlet map picker (web and phone): Amazon Location Service.
     | `map_key` loads the map tiles in the browser and the app's map page, so
     | it is visible to users: an API key allowed only geo-maps:GetTile and
     | locked to https://ronda.asia/* as a referrer. `places_key` stays on the
     | server, for searching and for the address at a pin: allowed
     | geo-places:Suggest, GetPlace and ReverseGeocode (the area lookup's key
     | works once those are ticked, so it is the default). Without map_key the
     | forms keep the plain Stamp location button.
     */
    'maps' => [
        'region'     => env('AMAZON_LOCATION_REGION', env('AREA_AMAZON_REGION', 'ap-southeast-1')),
        'map_key'    => env('AMAZON_MAP_KEY'),
        'places_key' => env('AMAZON_PLACES_KEY', env('AREA_AMAZON_KEY')),
        // Standard | Monochrome | Hybrid | Satellite
        'style'      => env('AMAZON_MAP_STYLE', 'Standard'),
        // Searches favour places near the map, and stay in Malaysia.
        'country'    => 'MYS',
        // [lng, lat] the map opens on before a pin is placed: Kuala Lumpur.
        'center'     => [101.6869, 3.1390],
        'timeout'    => (int) env('AMAZON_LOCATION_TIMEOUT', 10),
    ],

    /*
     | Claude (daily digest and the rep assistant on the outlet page), called
     | through the Claude API with a key from the Claude Console
     | (ANTHROPIC_API_KEY). Leave the key empty to run without AI: the
     | features then fall back to a plain template, and Ask Ronda says it is
     | not set up. `model` defaults to claude-haiku-5-5, the lowest-cost
     | Claude. `assistant_effort` is how hard Claude thinks for the rep
     | assistant's quick answers (low | medium | high).
     */
    'claude' => [
        'enabled'    => (bool) env('CLAUDE_ENABLED', true),
        'api_key'    => env('ANTHROPIC_API_KEY'),
        'model'      => env('CLAUDE_MODEL'),
        'max_tokens' => (int) env('CLAUDE_MAX_TOKENS', 16000),
        // Ask Ronda's ceiling per answer, thinking included: room for a
        // phone-sized reply, and a cap on what a misused chat can cost.
        'chat_max_tokens' => (int) env('CLAUDE_CHAT_MAX_TOKENS', 2000),

        'assistant_effort' => env('CLAUDE_ASSIST_EFFORT', 'low'),
    ],
];
