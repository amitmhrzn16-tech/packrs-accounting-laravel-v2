<?php

/*
 * Reading "inside or outside the valley, and which town" from a label.
 *
 * The valley's places come from config/delivery_areas.php and the towns from
 * the DMS form itself. Here is only what neither of them says.
 */
return [

    // Districts and zones. They say "outside", but not which town.
    'districts' => [
        'achham', 'arghakhanchi', 'baglung', 'baitadi', 'bajhang', 'bajura', 'banke', 'bara', 'bardiya', 'bhojpur',
        'chitwan', 'chitawan', 'dadeldhura', 'dailekh', 'dang', 'darchula', 'dhading', 'dhankuta', 'dhanusha', 'dolakha',
        'dolpa', 'doti', 'gorkha', 'gulmi', 'humla', 'ilam', 'jajarkot', 'jhapa', 'jumla', 'kailali', 'kalikot',
        'kanchanpur', 'kapilvastu', 'kapilbastu', 'kaski', 'kavre', 'khotang', 'lamjung', 'mahottari', 'makwanpur',
        'manang', 'morang', 'mugu', 'mustang', 'myagdi', 'nawalparasi', 'nuwakot', 'okhaldhunga', 'palpa', 'panchthar',
        'parbat', 'parsa', 'pyuthan', 'ramechhap', 'rasuwa', 'rautahat', 'rolpa', 'rukum', 'rupandehi', 'salyan',
        'sankhuwasabha', 'saptari', 'sarlahi', 'sindhuli', 'sindhupalchok', 'siraha', 'solukhumbu', 'sunsari', 'surkhet',
        'syangja', 'tanahun', 'tanahu', 'taplejung', 'terhathum', 'udayapur', 'nawalpur',
    ],

    // Towns the DMS form doesn't have. Known, so that "Bidur, Chautara" isn't
    // taken for the other Chautara.
    'not_on_the_form' => ['bidur'],

    // Another name for a town on the DMS form's list, as the office enters it.
    'also_called' => [
        'bharatpur' => 'NARAYANGHAT',
        'narayangarh' => 'NARAYANGHAT',
        'gaindakot' => 'GAIDAKOT',
        'birtamode' => 'BIRTAMOD',
    ],

    // Valley places whose names are found in many towns. Beside the name of an
    // outside town they mean the one there: "Pokhara, New Road".
    'found_everywhere' => [
        'newroad', 'new road', 'nayabazar', 'fulbari', 'shantinagar', 'srijananagar', 'nayabasti', 'mahendrapul',
        'teaching hospital', 'airport', 'new buspark', 'new plaza', 'shivachowk', 'shital', 'jalpa', 'milan',
    ],

    // Words on a label that name another way of sending it.
    'other_couriers' => [
        'pathao', 'indrive', 'in drive', 'yango', 'upaya', 'aramex', 'dhl', 'fedex', 'gaau besi', 'gaaubesi', 'pick and drop',
        'pickndrop', 'sajha', 'himalayan', 'direct way', 'dash', 'yeti', 'super kinetic', 'self pickup', 'self pick up',
    ],
];
