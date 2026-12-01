<?php

/*
|--------------------------------------------------------------------------
| Moka's voice
|--------------------------------------------------------------------------
|
| Moka speaks with a recorded neural voice (Microsoft "Maisie", en-GB)
| wherever a file was made for the sentence, and with the phone's own
| voice otherwise. Files are made by scripts/moka-voice.py for these fixed
| lines and for every Ask & Answer sentence, kept in document/moka/ (out of
| git) and served from the download host: <MEDIA_BASE_URL>/moka/<hash>.mp3,
| where the hash is the first 20 hex characters of the SHA-1 of the
| sentence with its spaces squeezed (window.eosVoice.teddy works it out the
| same way). A changed line needs the script run again and an upload.
|
*/

return [

    'voice' => 'en-GB-MaisieNeural',

    'lines' => [
        'hello' => "Hi! I'm Moka. Let's practise together!",
        'ready' => 'Hi! Ready to practise?',
        'nice' => 'Nice one!',
        'almost_again' => 'Almost! Try again.',
        'almost_next' => 'Almost! Next one.',
        'caught' => 'Oops! You caught me.',
        'day_done' => 'Day done! Great job!',
        'streak' => 'So many days in a row! Well done!',
        'mission_done' => 'You did it! Mission done!',
        'bye' => 'See you tomorrow!',
        'friends' => 'Hi friends! Have fun!',
        'daily_fallback' => 'What did you do today?',
    ],

];
