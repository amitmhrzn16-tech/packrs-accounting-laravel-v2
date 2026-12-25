<?php

/*
 * Nepali festivals and public holidays, by the day they fell or fall on.
 *
 * Most follow the moon, so their Bikram Sambat day and their Gregorian day both
 * move every year and neither can be worked out from the other. Dates are Hamro
 * Patro's public holiday lists for 2080 to 2083, read on 25 December 2026; those
 * of 2083 agree with the government's list as printed by Pradhan & Associates.
 *
 * To add a year, add its dates to `days`: Gregorian day => Nepali date. The
 * forecast warns when it looks past the last one.
 *
 * before / after: how many days on either side the festival can change what
 * vendors send. `moves` marks the two that change whole weeks.
 */
return [

    // The last day the lists above cover: the end of Chaitra 2083.
    'known_until' => '2027-04-13',

    'festivals' => [
        'new_year' => ['name' => 'Nepali New Year', 'before' => 3, 'after' => 1, 'days' => [
            '2023-04-14' => 'Baishakh 1, 2080', '2024-04-13' => 'Baishakh 1, 2081', '2025-04-14' => 'Baishakh 1, 2082', '2026-04-14' => 'Baishakh 1, 2083',
        ]],
        'labour_day' => ['name' => 'Labour Day', 'before' => 1, 'after' => 1, 'days' => [
            '2023-05-01' => 'Baishakh 18, 2080', '2024-05-01' => 'Baishakh 19, 2081', '2025-05-01' => 'Baishakh 18, 2082', '2026-05-01' => 'Baishakh 18, 2083',
        ]],
        'buddha_jayanti' => ['name' => 'Buddha Jayanti', 'before' => 1, 'after' => 1, 'days' => [
            '2023-05-05' => 'Baishakh 22, 2080', '2024-05-23' => 'Jestha 10, 2081', '2025-05-12' => 'Baishakh 29, 2082', '2026-05-01' => 'Baishakh 18, 2083',
        ]],
        'republic_day' => ['name' => 'Republic Day', 'before' => 1, 'after' => 1, 'days' => [
            '2023-05-29' => 'Jestha 15, 2080', '2024-05-28' => 'Jestha 15, 2081', '2025-05-29' => 'Jestha 15, 2082', '2026-05-29' => 'Jestha 15, 2083',
        ]],
        'janai_purnima' => ['name' => 'Janai Purnima', 'before' => 2, 'after' => 0, 'days' => [
            '2023-08-31' => 'Bhadra 14, 2080', '2024-08-19' => 'Bhadra 3, 2081', '2025-08-09' => 'Shrawan 24, 2082', '2026-08-28' => 'Bhadra 12, 2083',
        ]],
        'gai_jatra' => ['name' => 'Gai Jatra', 'before' => 0, 'after' => 1, 'days' => [
            '2023-09-01' => 'Bhadra 15, 2080', '2024-08-20' => 'Bhadra 4, 2081', '2025-08-10' => 'Shrawan 25, 2082', '2026-08-29' => 'Bhadra 13, 2083',
        ]],
        'krishna_janmashtami' => ['name' => 'Krishna Janmashtami', 'before' => 1, 'after' => 1, 'days' => [
            '2023-09-06' => 'Bhadra 20, 2080', '2024-08-26' => 'Bhadra 10, 2081', '2025-08-16' => 'Shrawan 31, 2082', '2026-09-04' => 'Bhadra 19, 2083',
        ]],
        'teej' => ['name' => 'Teej', 'before' => 7, 'after' => 1, 'days' => [
            '2023-09-18' => 'Ashwin 1, 2080', '2024-09-06' => 'Bhadra 21, 2081', '2025-08-26' => 'Bhadra 10, 2082', '2026-09-14' => 'Bhadra 29, 2083',
        ]],
        'constitution_day' => ['name' => 'Constitution Day', 'before' => 0, 'after' => 1, 'days' => [
            '2023-09-20' => 'Ashwin 3, 2080', '2024-09-19' => 'Ashwin 3, 2081', '2025-09-19' => 'Ashwin 3, 2082', '2026-09-19' => 'Ashwin 3, 2083',
        ]],
        'indra_jatra' => ['name' => 'Indra Jatra', 'before' => 0, 'after' => 1, 'days' => [
            '2023-09-28' => 'Ashwin 11, 2080', '2024-09-17' => 'Ashwin 1, 2081', '2025-09-06' => 'Bhadra 21, 2082', '2026-09-25' => 'Ashwin 9, 2083',
        ]],
        // Counted from Bijaya Dashami. Ghatasthapana is nine or ten days before.
        'dashain' => ['name' => 'Dashain', 'day_name' => 'Bijaya Dashami', 'before' => 24, 'after' => 8, 'moves' => true, 'days' => [
            '2023-10-24' => 'Kartik 7, 2080', '2024-10-12' => 'Ashwin 26, 2081', '2025-10-02' => 'Ashwin 16, 2082', '2026-10-21' => 'Kartik 4, 2083',
        ]],
        // Counted from Laxmi Puja. Bhai Tika is three days after.
        'tihar' => ['name' => 'Tihar', 'day_name' => 'Laxmi Puja', 'before' => 9, 'after' => 8, 'moves' => true, 'days' => [
            '2023-11-12' => 'Kartik 26, 2080', '2024-10-31' => 'Kartik 15, 2081', '2025-10-20' => 'Kartik 3, 2082', '2026-11-08' => 'Kartik 22, 2083',
        ]],
        'chhath' => ['name' => 'Chhath', 'before' => 0, 'after' => 0, 'days' => [
            '2023-11-19' => 'Mangsir 3, 2080', '2024-11-07' => 'Kartik 22, 2081', '2025-10-27' => 'Kartik 10, 2082', '2026-11-15' => 'Kartik 29, 2083',
        ]],
        'yomari_punhi' => ['name' => 'Yomari Punhi, Udhauli', 'before' => 0, 'after' => 0, 'days' => [
            '2023-12-26' => 'Paush 10, 2080', '2024-12-15' => 'Mangsir 30, 2081', '2025-12-04' => 'Mangsir 18, 2082', '2026-12-24' => 'Paush 9, 2083',
        ]],
        'christmas' => ['name' => 'Christmas', 'before' => 3, 'after' => 1, 'days' => [
            '2023-12-25' => 'Paush 9, 2080', '2024-12-25' => 'Paush 10, 2081', '2025-12-25' => 'Paush 10, 2082', '2026-12-25' => 'Paush 10, 2083',
        ]],
        'tamu_lhosar' => ['name' => 'Tamu Lhosar', 'before' => 2, 'after' => 1, 'days' => [
            '2023-12-31' => 'Paush 15, 2080', '2024-12-30' => 'Paush 15, 2081', '2025-12-30' => 'Paush 15, 2082', '2026-12-30' => 'Paush 15, 2083',
        ]],
        'prithvi_jayanti' => ['name' => 'Prithvi Jayanti', 'before' => 0, 'after' => 1, 'days' => [
            '2024-01-12' => 'Paush 27, 2080', '2025-01-11' => 'Paush 27, 2081', '2026-01-11' => 'Paush 27, 2082', '2027-01-11' => 'Paush 27, 2083',
        ]],
        'maghe_sankranti' => ['name' => 'Maghe Sankranti', 'before' => 1, 'after' => 1, 'days' => [
            '2024-01-15' => 'Magh 1, 2080', '2025-01-14' => 'Magh 1, 2081', '2026-01-15' => 'Magh 1, 2082', '2027-01-15' => 'Magh 1, 2083',
        ]],
        'martyrs_day' => ['name' => "Martyrs' Day", 'before' => 0, 'after' => 0, 'days' => [
            '2025-01-29' => 'Magh 16, 2081', '2026-01-30' => 'Magh 16, 2082', '2027-01-30' => 'Magh 16, 2083',
        ]],
        'sonam_lhosar' => ['name' => 'Sonam Lhosar', 'before' => 2, 'after' => 1, 'days' => [
            '2024-02-10' => 'Magh 27, 2080', '2025-01-30' => 'Magh 17, 2081', '2026-01-19' => 'Magh 5, 2082', '2027-02-07' => 'Magh 24, 2083',
        ]],
        // Not on the list for 2081.
        'saraswati_puja' => ['name' => 'Saraswati Puja', 'before' => 1, 'after' => 0, 'days' => [
            '2024-02-14' => 'Falgun 2, 2080', '2026-01-23' => 'Magh 9, 2082', '2027-02-11' => 'Magh 28, 2083',
        ]],
        'democracy_day' => ['name' => 'Democracy Day', 'before' => 0, 'after' => 0, 'days' => [
            '2024-02-19' => 'Falgun 7, 2080', '2025-02-19' => 'Falgun 7, 2081', '2026-02-19' => 'Falgun 7, 2082', '2027-02-19' => 'Falgun 7, 2083',
        ]],
        'shivaratri' => ['name' => 'Maha Shivaratri', 'before' => 1, 'after' => 1, 'days' => [
            '2024-03-08' => 'Falgun 25, 2080', '2025-02-26' => 'Falgun 14, 2081', '2026-02-15' => 'Falgun 3, 2082', '2027-03-06' => 'Falgun 22, 2083',
        ]],
        'gyalpo_lhosar' => ['name' => 'Gyalpo Lhosar', 'before' => 1, 'after' => 0, 'days' => [
            '2024-03-11' => 'Falgun 28, 2080', '2025-02-28' => 'Falgun 16, 2081', '2026-02-18' => 'Falgun 6, 2082', '2027-03-09' => 'Falgun 25, 2083',
        ]],
        'womens_day' => ['name' => "Women's Day", 'before' => 2, 'after' => 0, 'days' => [
            '2024-03-08' => 'Falgun 25, 2080', '2025-03-08' => 'Falgun 24, 2081', '2026-03-08' => 'Falgun 24, 2082', '2027-03-08' => 'Falgun 24, 2083',
        ]],
        'holi' => ['name' => 'Holi (Fagu Purnima)', 'before' => 3, 'after' => 1, 'days' => [
            '2024-03-24' => 'Chaitra 11, 2080', '2025-03-13' => 'Falgun 29, 2081', '2026-03-02' => 'Falgun 18, 2082', '2027-03-21' => 'Chaitra 7, 2083',
        ]],
        'ghode_jatra' => ['name' => 'Ghode Jatra', 'before' => 0, 'after' => 1, 'days' => [
            '2024-04-08' => 'Chaitra 26, 2080', '2025-03-29' => 'Chaitra 16, 2081', '2026-03-18' => 'Chaitra 4, 2082', '2027-04-06' => 'Chaitra 23, 2083',
        ]],
    ],

    /*
     * Days that were quiet or shut for a reason that does not come round again,
     * so they teach the forecast nothing about a normal day.
     */
    'one_off' => [
        '2025-09-08' => 'Gen Z protest', '2025-09-09' => 'Gen Z protest', '2025-09-10' => 'Curfew', '2025-09-11' => 'Curfew', '2025-09-12' => 'Curfew',
        '2025-09-13' => 'Curfew', '2025-09-17' => 'National mourning',
        '2026-03-04' => 'Election', '2026-03-05' => 'Election', '2026-03-06' => 'Election',
    ],
];
