<?php

/*
 * The areas Packrs delivered in December 2026, read from about 10,000
 * delivered parcels: places a parcel went to the same rider at least 6 times
 * in 10. A start for the area list, used once by the button on the Delivery
 * Areas page. After that the areas live in the database.
 *
 * covers: who takes the parcels when the riders of an area are away and no
 * relief rider is in, first choice first.
 *
 * Which rider holds which area is not here: it is read from where each of them
 * delivers.
 */
return [

    'areas' => [
        'Suryabinayak' => [
            'covers' => ['Bhaktapur city', 'Pepsicola', 'Imadol'],
            'places' => ['suryabinayak', 'balkot', 'naya thimi', 'jadibuti', 'narephat', 'katunje', 'sirutar', 'jagati', 'sipadol', 'dadhikot', 'gundu', 'gamcha', 'chardobato', 'new thimi', 'pandubazar', 'srijananagar'],
        ],
        'Bhaktapur city' => [
            'covers' => ['Suryabinayak', 'Pepsicola', 'Jorpati'],
            'places' => ['duwakot', 'radhe radhe', 'sano thimi', 'purano thimi', 'bode', 'kamalbinayak', 'nikosera', 'khwopa', 'chyamasingh', 'byasi'],
        ],
        'Pepsicola' => [
            'covers' => ['Jorpati', 'Suryabinayak'],
            'places' => ['pepsicola', 'kadaghari', 'mulpani', 'gothatar', 'kageshwori', 'kaushaltar', 'suncity', 'force park', 'harhar mahadev', 'tejbinayak', 'town planning'],
        ],
        'Imadol' => [
            'covers' => ['Satdobato', 'Koteshwor and Baneshwor', 'Suryabinayak'],
            'places' => ['imadol', 'tikathali', 'lubhu', 'gwarko', 'balkumari', 'changathali', 'sanagaun', 'bojepokhari', 'shital', 'siddhipur', 'chyasal', 'tempo park', 'lamatar', 'kist', 'mahalaxmi'],
        ],
        'Satdobato' => [
            'covers' => ['Patan', 'Bhaisepati', 'Imadol'],
            'places' => ['satdobato', 'dhapakhel', 'hattiban', 'godawari', 'chapagaun', 'harisiddhi', 'thecho', 'khumaltar', 'sunakothi', 'thaiba', 'taukhel', 'patan sundhara', 'dholahiti', 'jharuwarashi'],
        ],
        'Patan' => [
            'covers' => ['Satdobato', 'Bhaisepati'],
            'places' => ['sanepa', 'jawalakhel', 'pulchowk', 'jhamsikhel', 'kupondole', 'kumaripati', 'jwagal', 'manbhawan', 'bhanimandal', 'ekantakuna', 'labim', 'chakupat', 'bakhundole', 'patan dhoka', 'thadodhunga', 'kupandole', 'jawalkhel', 'gabahal'],
        ],
        'Bhaisepati' => [
            'covers' => ['Kalanki', 'Patan', 'Satdobato'],
            'places' => ['bhaisepati', 'nakhu', 'nakhipot', 'kusunti', 'thasikhel', 'khokana', 'bagdol', 'medicity', 'talchikhel', 'karyabinayak', 'tikhidewal', 'mahalaxmisthan'],
        ],
        'Kirtipur' => [
            'covers' => ['Kalanki', 'Swoyambhu'],
            'places' => ['kirtipur', 'thankot', 'satungal', 'chandragiri', 'gurjudhara', 'matatirtha', 'panga', 'checkpost', 'machegaun', 'balambu', 'dhalpa', 'dahachowk', 'tyanglaphat', 'champadevi', 'chovar', 'taudaha'],
        ],
        'Kalanki' => [
            'covers' => ['Bhaisepati', 'Swoyambhu', 'City centre'],
            'places' => ['kalanki', 'naikap', 'kuleshwor', 'kalimati', 'syuchatar', 'purano naikap', 'maitrinagar', 'ravi bhawan', 'soalteemode'],
        ],
        'City centre' => [
            'covers' => ['Samakhusi', 'Kalanki', 'Swoyambhu'],
            'places' => ['thamel', 'nayabazar', 'teku', 'newroad', 'basantapur', 'tripureshwor', 'dallu', 'tahachal', 'jamal', 'chhetrapati', 'ason', 'sorakhutte', 'nardevi', 'dhalko', 'khusibu', 'mahabouddha', 'jyatha', 'bhurungkhel', 'kaldhara', 'kantipath', 'sankata', 'civil mall', 'indrachowk', 'bishal bazar', 'jaishidewal', 'paknajol'],
        ],
        'Swoyambhu' => [
            'covers' => ['Kalanki', 'City centre', 'Samakhusi'],
            'places' => ['swoyambhu', 'sitapaila', 'banasthali', 'raniban', 'nagarjun', 'bafal', 'sano bharyang', 'thulo bharyang', 'dhungedhara', 'chamati', 'ramkot', 'chhauni', 'bijeshwori', 'kimdol', 'boharatar', 'buddha park', 'swayambhu', 'swyambhu', 'syambhu'],
        ],
        'Tarkeshwor' => [
            'covers' => ['Samakhusi', 'Swoyambhu'],
            'places' => ['tarkeshwor', 'manamaiju', 'machhapokhari', 'baniyatar', 'lolang', 'nepaltar', 'jarankhu', 'phutung', 'goldhunga', 'kavresthali', 'sesmati', 'meghacity', 'dharmasthali', 'gongabu ganesthan', 'indrenipul', 'sanopul', 'jalpa', 'dhalmal', 'lambagar', 'dhaneshwor', 'guheshwori', 'suryadarshan'],
        ],
        'Samakhusi' => [
            'covers' => ['Budhanilkantha', 'Tarkeshwor', 'City centre'],
            'places' => ['samakhusi', 'basundhara', 'lazimpat', 'gongabu', 'panipokhari', 'maharajgunj', 'ranibari', 'new buspark', 'mhepi', 'lainchaur', 'kapurdhara', 'uttardhoka', 'pabitranagar', 'teaching hospital', 'bg mall', 'greenland'],
        ],
        'Budhanilkantha' => [
            'covers' => ['Kapan', 'Samakhusi', 'Tarkeshwor'],
            'places' => ['budhanilkantha', 'dhapasi', 'hattigauda', 'pasikot', 'grande', 'golfutar', 'bansbari', 'hepali', 'chapal karkhana', 'chapali', 'gangalal', 'tokha milan', 'basbari'],
        ],
        'Kapan' => [
            'covers' => ['Bouddha', 'Budhanilkantha'],
            'places' => ['kapan', 'sukedhara', 'dhumbarahi', 'chunikhel', 'bhangal', 'mandikatar', 'baluwakhani', 'nilopul', 'aakashe dhara', 'jyotinagar'],
        ],
        'Bouddha' => [
            'covers' => ['Jorpati', 'Kapan'],
            'places' => ['gokarna', 'gokarneshwor', 'makalbari', 'nayapati', 'tinchuli', 'aarubari', 'sundarijal', 'ramhiti', 'faika', 'chuchepati', 'mahankal', 'saraswatinagar', 'simaltar', 'besigaun', 'attarkhel', 'suntakhan', 'fulbari'],
        ],
        'Jorpati' => [
            'covers' => ['Bouddha', 'Pepsicola'],
            'places' => ['nayabasti', 'sankhu', 'thali', 'danchi', 'gaurighat', 'kumarigal', 'dakshindhoka', 'tamang gumba', 'tushal', 'maijubahal', 'shankharapur', 'shivachowk', 'narayantar'],
        ],
        'Koteshwor and Baneshwor' => [
            'covers' => ['Anamnagar', 'Pepsicola', 'Imadol'],
            'places' => ['baneshwor', 'koteshwor', 'tinkune', 'sinamangal', 'shantinagar', 'mid baneshwor', 'old baneshwor', 'new baneshwor', 'battisputali', 'gaushala', 'airport', 'subidhanagar', 'bhimsengola', 'mahadevsthan', 'setopul', 'sahayoginagar', 'tarahall', 'eyeplex', 'pashupati', 'purano baneshwor', 'tilganga', 'jagritinagar'],
        ],
        'Anamnagar' => [
            'covers' => ['Koteshwor and Baneshwor', 'Naxal', 'City centre'],
            'places' => ['anamnagar', 'sankhamul', 'maitidevi', 'thapathali', 'ghattekulo', 'babarmahal', 'buddhanagar', 'kalopul', 'sifal', 'gyaneshwor', 'bijuli bazar', 'aloknagar', 'annapurna neuro', 'maitighar', 'mitrapark'],
        ],
        'Naxal' => [
            'covers' => ['Samakhusi', 'City centre', 'Anamnagar'],
            'places' => ['baluwatar', 'naxal', 'putalisadak', 'dillibazar', 'kamalpokhari', 'kamaladi', 'bagbazar', 'gairidhara', 'chandol', 'durbarmarg', 'hattisar', 'new plaza', 'hadigaun', 'bishalnagar', 'tangal', 'nagpokhari', 'kalikasthan', 'durbar marga'],
        ],
    ],

    // Two riders share these, near half each. A person says whose they are.
    'between' => [
        'tokha', 'bouddha', 'jorpati', 'balaju', 'thimi', 'lokanthali', 'chabahil', 'gathaghar', 'sallaghari', 'lagankhel',
        'ratopul', 'dhobighat', 'balkhu', 'chundevi', 'sundhara', 'min bhawan', 'chakrapath', 'thapagaun', 'changunarayan',
    ],

    // An address with nothing but one of these could be anywhere.
    'only_the_city' => ['kathmandu', 'ktm', 'lalitpur', 'bhaktapur', 'bkt', 'madhyapur', 'madhyapur thimi', 'patan'],
];
