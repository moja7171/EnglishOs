<?php

/*
|--------------------------------------------------------------------------
| Shadowing lines from each mission's Listening audio
|--------------------------------------------------------------------------
|
| Day 1 (right after Listening) shadows 5 lines and Day 4 another 8, all
| from Day 1's Listening audio (see App\Services\ListeningShadowLines and
| config/missions.php shadow_steps). Each line is a whole, clear sentence
| picked by hand, with its start and end (seconds) taken from the audio's
| word-level Whisper timing (listening_words in
| document/Mxx/shadow_timestamps.json), so it plays and pauses exactly
| where it is said. Add 5 + 8 lines with every new mission.
|
*/

return [
    'M01' => [
        1 => [
            ['text' => 'If I\'ve had enough sleep, I can get up early.', 'start' => 51.3, 'end' => 53.28],
            ['text' => 'But I do like sleeping in sometimes, especially at the weekends.', 'start' => 75.18, 'end' => 79.62],
            ['text' => 'Does that mean that you\'re a morning person?', 'start' => 84.8, 'end' => 86.92],
            ['text' => 'I always have breakfast before I leave the house.', 'start' => 124.79, 'end' => 127.63],
            ['text' => 'Sometimes I skip breakfast because when I wake up, I\'m not hungry.', 'start' => 176.71, 'end' => 182.51],
        ],
        4 => [
            ['text' => 'Today, we are talking about our morning routines.', 'start' => 32.04, 'end' => 35.78],
            ['text' => 'If I haven\'t, I want to sleep in.', 'start' => 53.98, 'end' => 55.9],
            ['text' => 'I also feel like my brain works better in the mornings.', 'start' => 68.22, 'end' => 71.7],
            ['text' => 'You never skip breakfast.', 'start' => 145.87, 'end' => 148.51],
            ['text' => 'No, unfortunately, I never oversleep.', 'start' => 202.0, 'end' => 206.68],
            ['text' => 'In fact, I usually wake up before my alarm.', 'start' => 206.68, 'end' => 210.56],
            ['text' => 'So sometimes if I don\'t set my alarm, I oversleep.', 'start' => 219.34, 'end' => 224.9],
            ['text' => 'I\'m not really a morning person.', 'start' => 355.53, 'end' => 357.25],
        ],
    ],
    'M02' => [
        1 => [
            ['text' => 'So Phil, do you have many old friends?', 'start' => 59.7, 'end' => 62.08],
            ['text' => 'So it is easier to stay in touch.', 'start' => 96.71, 'end' => 98.57],
            ['text' => 'So I do have a couple of friendship groups.', 'start' => 104.41, 'end' => 106.83],
            ['text' => 'So to lose touch is to lose that contact that you have with them.', 'start' => 171.09, 'end' => 175.97],
            ['text' => 'However, you can get back in touch with someone.', 'start' => 300.22, 'end' => 303.52],
        ],
        4 => [
            ['text' => 'Have you got any plans for this week coming up?', 'start' => 35.44, 'end' => 37.8],
            ['text' => 'I\'ve known them since I was in year eight.', 'start' => 44.38, 'end' => 48.72],
            ['text' => 'Well, Becca, today we\'re talking about old friends.', 'start' => 49.12, 'end' => 52.76],
            ['text' => 'Do you have many old friends that you see often?', 'start' => 85.5, 'end' => 88.13],
            ['text' => 'I mean, luckily for myself, we don\'t live very far away.', 'start' => 89.89, 'end' => 95.39],
            ['text' => 'You don\'t notice it when it happens, do you really?', 'start' => 179.41, 'end' => 182.87],
            ['text' => 'You just, I don\'t know, you just don\'t see them for a long time.', 'start' => 188.91, 'end' => 192.33],
            ['text' => 'That is to start seeing them or speaking to them again.', 'start' => 303.52, 'end' => 306.92],
        ],
    ],
    'M03' => [
        1 => [
            ['text' => 'What do you have to do in your job?', 'start' => 10.46, 'end' => 13.28],
            ['text' => 'I work for a publishing company.', 'start' => 45.14, 'end' => 47.14],
            ['text' => 'Or even I run my own business.', 'start' => 107.36, 'end' => 110.04],
            ['text' => 'I have to look after patients, give them medicine, and make sure they\'re comfortable.', 'start' => 203.26, 'end' => 208.98],
            ['text' => 'I\'m responsible for the whole design process.', 'start' => 228.98, 'end' => 231.96],
        ],
        4 => [
            ['text' => 'What kind of company do you work for?', 'start' => 14.14, 'end' => 15.7],
            ['text' => 'I work in online education.', 'start' => 42.62, 'end' => 44.3],
            ['text' => 'So you can say things like, I work in finance.', 'start' => 53.54, 'end' => 56.74],
            ['text' => 'I work in a school, teaching modern languages.', 'start' => 71.52, 'end' => 74.56],
            ['text' => 'I work for a law firm based in Frankfurt.', 'start' => 103.06, 'end' => 107.36],
            ['text' => 'So I work for myself.', 'start' => 110.04, 'end' => 111.86],
            ['text' => 'I\'m responsible for about 20 to 30 patients.', 'start' => 209.56, 'end' => 212.92],
            ['text' => 'I started my own small pharmacy, so I\'m also a business owner.', 'start' => 282.58, 'end' => 287.32],
        ],
    ],
    'M04' => [
        1 => [
            ['text' => 'I like a bit of everything, really.', 'start' => 16.5, 'end' => 18.6],
            ['text' => 'What are some typical Spanish dishes?', 'start' => 69.82, 'end' => 71.92],
            ['text' => 'It\'s not bad, but it\'s a little bland.', 'start' => 177.79, 'end' => 180.49],
            ['text' => 'I take a packed lunch to work, and then eat leftovers in the evening.', 'start' => 249.65, 'end' => 253.55],
            ['text' => 'Plus, I prefer eating home-cooked, fresh food.', 'start' => 268.46, 'end' => 271.35],
        ],
        4 => [
            ['text' => 'What kind of food do you like?', 'start' => 15.52, 'end' => 16.92],
            ['text' => 'What\'s British cuisine like?', 'start' => 29.34, 'end' => 30.64],
            ['text' => 'I\'ve never really had much Spanish food.', 'start' => 55.16, 'end' => 57.94],
            ['text' => 'They should be fresh and crunchy.', 'start' => 172.65, 'end' => 174.71],
            ['text' => 'A dish like this should be rich, spicy, and a little sour.', 'start' => 180.21, 'end' => 184.23],
            ['text' => 'For lunch, I eat in the canteen at work.', 'start' => 225.22, 'end' => 227.97],
            ['text' => 'I don\'t cook much, maybe once or twice a week.', 'start' => 295.46, 'end' => 298.28],
            ['text' => 'You can eat the leftovers on another day.', 'start' => 362.74, 'end' => 365.3],
        ],
    ],
    'M05' => [
        1 => [
            ['text' => 'What do you like doing in your free time?', 'start' => 11.5, 'end' => 13.7],
            ['text' => 'In my free time, I like playing basketball.', 'start' => 105.56, 'end' => 108.62],
            ['text' => 'I only go shopping once or twice a year.', 'start' => 213.07, 'end' => 216.55],
            ['text' => 'My French friend got me into climbing.', 'start' => 286.29, 'end' => 289.24],
            ['text' => 'But now I enjoy it, especially when I beat my brother.', 'start' => 350.88, 'end' => 355.01],
        ],
        4 => [
            ['text' => 'Do you have any interesting hobbies?', 'start' => 14.1, 'end' => 16.36],
            ['text' => 'For example, I love going swimming.', 'start' => 146.26, 'end' => 149.19],
            ['text' => 'I absolutely hate playing football.', 'start' => 179.33, 'end' => 182.41],
            ['text' => 'I play football every Tuesday evening.', 'start' => 207.07, 'end' => 209.95],
            ['text' => 'For example, I started playing tennis when I was ten.', 'start' => 272.5, 'end' => 276.68],
            ['text' => 'When I was younger, my dad got me into photography.', 'start' => 321.41, 'end' => 325.31],
            ['text' => 'I play every weekend at the park near my house.', 'start' => 334.06, 'end' => 337.31],
            ['text' => 'Sometimes I play with my brother, or sometimes with a friend.', 'start' => 337.88, 'end' => 341.07],
        ],
    ],
    'M06' => [
        1 => [
            ['text' => 'So I decided to change to French instead.', 'start' => 30.08, 'end' => 33.42],
            ['text' => 'I just tried to say something and she was so patient.', 'start' => 121.85, 'end' => 125.87],
            ['text' => 'I decided to go to a local meetup group.', 'start' => 134.75, 'end' => 137.97],
            ['text' => 'I didn\'t really understand very much and I mostly listened.', 'start' => 165.85, 'end' => 170.33],
            ['text' => 'When did you start to learn English?', 'start' => 347.19, 'end' => 349.59],
        ],
        4 => [
            ['text' => 'Maybe there was a problem with the language and me.', 'start' => 16.82, 'end' => 20.58],
            ['text' => 'First of all, she helped answer all my questions.', 'start' => 100.75, 'end' => 103.57],
            ['text' => 'It was a group of people all speaking together.', 'start' => 162.85, 'end' => 165.63],
            ['text' => 'But it helped me to realize that this is a real language.', 'start' => 173.91, 'end' => 179.33],
            ['text' => 'So I moved to Paris and lived with the French family.', 'start' => 208.76, 'end' => 212.66],
            ['text' => 'But we learned from each other.', 'start' => 267.6, 'end' => 269.59],
            ['text' => 'When I went to that French class, I had a great time.', 'start' => 287.15, 'end' => 291.73],
            ['text' => 'This helped me to learn French a lot.', 'start' => 326.93, 'end' => 329.15],
        ],
    ],
    'M07' => [
        1 => [
            ['text' => 'So where did you grow up?', 'start' => 22.18, 'end' => 24.28],
            ['text' => 'My mum used to pay rent.', 'start' => 79.02, 'end' => 80.82],
            ['text' => 'Did you have any brothers or sisters?', 'start' => 107.25, 'end' => 109.53],
            ['text' => 'What did you think of school when you were young?', 'start' => 146.83, 'end' => 149.31],
            ['text' => 'My mum used to make it with milk.', 'start' => 235.28, 'end' => 237.64],
        ],
        4 => [
            ['text' => 'So where were you born and when were you born?', 'start' => 0.84, 'end' => 5.24],
            ['text' => 'She rented this house from this man who was ill.', 'start' => 66.74, 'end' => 70.56],
            ['text' => 'We lived in the two back rooms.', 'start' => 80.82, 'end' => 83.86],
            ['text' => 'Well, I used to think it was a poor house, really.', 'start' => 96.93, 'end' => 102.37],
            ['text' => 'And you two were thick as thieves.', 'start' => 131.15, 'end' => 133.25],
            ['text' => 'She used to hit him because he used to smoke.', 'start' => 143.97, 'end' => 146.33],
            ['text' => 'So Nana, what was a normal day like when you were young?', 'start' => 189.24, 'end' => 194.72],
            ['text' => 'Okay, but were there supermarkets?', 'start' => 297.2, 'end' => 301.5],
        ],
    ],
    'M08' => [
        1 => [
            ['text' => 'Why do you think we stayed close even when I moved abroad?', 'start' => 79.72, 'end' => 84.86],
            ['text' => 'I think we stayed close because we stayed in touch.', 'start' => 109.86, 'end' => 114.14],
            ['text' => 'We would video call fairly regularly.', 'start' => 115.2, 'end' => 117.8],
            ['text' => 'Were you ever surprised that we didn\'t drift apart?', 'start' => 154.9, 'end' => 158.52],
            ['text' => 'I think we both put the effort in.', 'start' => 217.02, 'end' => 218.98],
        ],
        4 => [
            ['text' => 'Do you remember the first time we actually spoke?', 'start' => 20.64, 'end' => 24.36],
            ['text' => 'You weren\'t my best friend then.', 'start' => 28.26, 'end' => 30.52],
            ['text' => 'I remember being in the playground.', 'start' => 37, 'end' => 40.22],
            ['text' => 'My best friend was leaving me.', 'start' => 104.62, 'end' => 106.92],
            ['text' => 'I have friends that I was very close with in school.', 'start' => 173.34, 'end' => 177.66],
            ['text' => 'It\'s just, you know, you grow up, you move apart.', 'start' => 181.46, 'end' => 183.28],
            ['text' => 'They say you need seven years of friendship with someone.', 'start' => 184.6, 'end' => 191.42],
            ['text' => 'And then that\'s a lifelong friend.', 'start' => 191.42, 'end' => 193.06],
        ],
    ],
    'M09' => [
        1 => [
            ['text' => 'Hanging out with people, it gives you energy,', 'start' => 41.38, 'end' => 43.58],
            ['text' => 'Maybe more reserved, we would say.', 'start' => 74.48, 'end' => 77.44],
            ['text' => 'And often introverts really like to be by themselves.', 'start' => 83.48, 'end' => 88.12],
            ['text' => 'Does it give you energy or does it take energy away?', 'start' => 132.0, 'end' => 136.16],
            ['text' => 'But now I need to recharge,', 'start' => 147.25, 'end' => 149.6],
        ],
        4 => [
            ['text' => 'It makes you super happy.', 'start' => 43.58, 'end' => 46],
            ['text' => 'A little bit more shy,', 'start' => 71.78, 'end' => 73.66],
            ['text' => 'Trying to find lots of people to hang out with.', 'start' => 102.69, 'end' => 105.94],
            ['text' => 'Then probably you are more of an introvert.', 'start' => 149.6, 'end' => 151.92],
            ['text' => 'You feel great, that was the best thing,', 'start' => 162.47, 'end' => 165.31],
            ['text' => 'It refreshed you, then you are an extrovert.', 'start' => 165.26, 'end' => 168.94],
            ['text' => 'I am an introvert.', 'start' => 179.36, 'end' => 180.99],
            ['text' => 'And that means that she gets so many more opportunities.', 'start' => 357.65, 'end' => 360.27],
        ],
    ],
    'M10' => [
        1 => [
            ['text' => 'How long have we been married?', 'start' => 9.5, 'end' => 11.7],
            ['text' => 'We\'ve been married eight years.', 'start' => 11.7, 'end' => 13.68],
            ['text' => 'We met each other the very first day of college.', 'start' => 36.4, 'end' => 40.48],
            ['text' => 'So don\'t rush into a relationship.', 'start' => 175.92, 'end' => 179.29],
            ['text' => 'So take it with a grain of salt.', 'start' => 168.74, 'end' => 171.03],
        ],
        4 => [
            ['text' => 'So we\'ve been married a little while.', 'start' => 31.04, 'end' => 34.04],
            ['text' => 'And a lot has happened during that time.', 'start' => 61.86, 'end' => 64.86],
            ['text' => 'Yeah, and that we still like each other.', 'start' => 90.75, 'end' => 92.95],
            ['text' => 'It means that you feel confident in your relationship.', 'start' => 123.97, 'end' => 127.78],
            ['text' => 'And it means it will last a long time.', 'start' => 131.25, 'end' => 133.19],
            ['text' => 'We have not been married for 50 years.', 'start' => 160.59, 'end' => 163.19],
            ['text' => 'And after dating, we didn\'t live together for four years.', 'start' => 186.61, 'end' => 192.79],
            ['text' => 'I think everybody can get upset sometimes.', 'start' => 333.58, 'end' => 336.26],
        ],
    ],
    'M11' => [
        1 => [
            ['text' => 'I want to know, would you rather work from home or at a workplace?', 'start' => 29.72, 'end' => 35.18],
            ['text' => 'Working from home is so convenient with small children.', 'start' => 116.25, 'end' => 119.43],
            ['text' => 'No, this is out of office.', 'start' => 196.19, 'end' => 199.56],
            ['text' => 'And then I can get back to it.', 'start' => 311.72, 'end' => 313.34],
            ['text' => 'How can I cut back so that I feel more balanced and happy?', 'start' => 352.04, 'end' => 355.4],
        ],
        4 => [
            ['text' => 'Let\'s start with our first question.', 'start' => 23.06, 'end' => 24.08],
            ['text' => 'I want to work in a castle overlooking a kingdom.', 'start' => 65.18, 'end' => 68.82],
            ['text' => 'I can help my kids.', 'start' => 122.73, 'end' => 124.67],
            ['text' => 'You might see this at the bottom of an email.', 'start' => 175.11, 'end' => 179.37],
            ['text' => 'Let\'s say you have a vacation Monday through Wednesday.', 'start' => 205.85, 'end' => 210.72],
            ['text' => 'Can you have this finished by EOD?', 'start' => 259.71, 'end' => 261.89],
            ['text' => 'I recently stopped watching hockey, which is my favorite sport.', 'start' => 328.22, 'end' => 331.5],
            ['text' => 'I think you owe it to yourself.', 'start' => 355.68, 'end' => 356.94],
        ],
    ],
    'M12' => [
        1 => [
            ['text' => 'We\'re going to be talking about education today.', 'start' => 6.88, 'end' => 9.64],
            ['text' => 'Dan was homeschooled until how old?', 'start' => 61.32, 'end' => 63.64],
            ['text' => 'The school also had scholarships and it was pretty much required.', 'start' => 215.69, 'end' => 219.5],
            ['text' => 'We felt pretty burdened post-college to pay back our student loans.', 'start' => 234.67, 'end' => 239.89],
            ['text' => 'And it\'s not common in the US to take a gap year.', 'start' => 299.91, 'end' => 302.91],
        ],
        4 => [
            ['text' => 'What age does school start in the U.S.?', 'start' => 11.12, 'end' => 14.5],
            ['text' => 'And this is where real school begins.', 'start' => 51.74, 'end' => 54.26],
            ['text' => 'My mom did a good job.', 'start' => 94.62, 'end' => 96.38],
            ['text' => 'Is it considered important?', 'start' => 125.42, 'end' => 127.14],
            ['text' => 'Of course you\'ll go to college.', 'start' => 142.8, 'end' => 143.7],
            ['text' => 'I think she said she was the first to go to college.', 'start' => 149.8, 'end' => 152.1],
            ['text' => 'Otherwise it was just too expensive.', 'start' => 225.33, 'end' => 227.22],
            ['text' => 'They paid a lot of money.', 'start' => 247.81, 'end' => 248.83],
        ],
    ],
    'M13' => [
        1 => [
            ['text' => 'Has that ever happened to you?', 'start' => 3.42, 'end' => 4.94],
            ['text' => 'I was wasting time on YouTube.', 'start' => 79.94, 'end' => 83.3],
            ['text' => 'There are too many distractions.', 'start' => 123.47, 'end' => 125.34],
            ['text' => 'I know it\'s hard to stay focused, but we need to push aside distractions.', 'start' => 154.43, 'end' => 159.28],
            ['text' => 'This app block was a game changer.', 'start' => 284.27, 'end' => 287.13],
        ],
        4 => [
            ['text' => 'Oh, I didn\'t hear what you said.', 'start' => 0, 'end' => 1.96],
            ['text' => 'It\'s just something that wastes your time.', 'start' => 77.52, 'end' => 80.16],
            ['text' => 'Google Maps has saved me so many times.', 'start' => 102.19, 'end' => 105.89],
            ['text' => 'We get lots of notifications on our phone all the time.', 'start' => 191.99, 'end' => 196.23],
            ['text' => 'Have you ever said something like this?', 'start' => 93.89, 'end' => 96.2],
            ['text' => 'And we haven\'t really noticed the world around us.', 'start' => 279.77, 'end' => 282.94],
            ['text' => 'I can even sleep better at night.', 'start' => 300.04, 'end' => 302.04],
            ['text' => 'Let me know in the comments.', 'start' => 356.45, 'end' => 358.19],
        ],
    ],
    'M14' => [
        1 => [
            ['text' => 'It\'s Friday evening and it\'s payday.', 'start' => 38.88, 'end' => 41.86],
            ['text' => 'Tonight she is finally going to start saving.', 'start' => 50.9, 'end' => 55.26],
            ['text' => 'If I buy them, I\'m actually saving money, right?', 'start' => 101.4, 'end' => 106.18],
            ['text' => 'The first way is to save first and not last.', 'start' => 288.56, 'end' => 291.83],
            ['text' => 'Spending wins in the short run, but saving wins in the long run.', 'start' => 369.39, 'end' => 373.51],
        ],
        4 => [
            ['text' => 'It\'s the end of the month.', 'start' => 0.38, 'end' => 2.04],
            ['text' => 'I didn\'t buy anything big.', 'start' => 9.6, 'end' => 11.88],
            ['text' => 'She\'s very good with other people\'s money.', 'start' => 35.58, 'end' => 38.88],
            ['text' => 'She sits down in the kitchen and she opens up her banking app.', 'start' => 43.86, 'end' => 48.68],
            ['text' => 'Coffee on the way to work, she spent 180.', 'start' => 123.84, 'end' => 127.56],
            ['text' => 'Lots of little things, nothing big.', 'start' => 139.64, 'end' => 142.3],
            ['text' => 'Most people spend first.', 'start' => 292.51, 'end' => 294.33],
            ['text' => 'So you might set aside a hundred euros a month.', 'start' => 329.43, 'end' => 333.35],
        ],
    ],
    'M15' => [
        1 => [
            ['text' => 'You might have the impulse to buy something.', 'start' => 56.42, 'end' => 58.82],
            ['text' => 'And I\'m sure we\'ve all made impulse purchases today.', 'start' => 64.44, 'end' => 68.36],
            ['text' => 'Our final piece of key vocabulary today is regret.', 'start' => 68.24, 'end' => 72.02],
            ['text' => 'Do you still think you need it?', 'start' => 326.94, 'end' => 330.88],
            ['text' => 'They are actively trying to get you to spend more money.', 'start' => 358.42, 'end' => 362],
        ],
        4 => [
            ['text' => 'So it\'s when you just do something.', 'start' => 54.22, 'end' => 56.38],
            ['text' => 'And in that case, you\'re buying it without really thinking about it.', 'start' => 59.42, 'end' => 64.78],
            ['text' => 'What\'s the actual reason for that?', 'start' => 100.38, 'end' => 102.42],
            ['text' => 'Well, it comes down to your brain chemistry.', 'start' => 103.76, 'end' => 106.9],
            ['text' => 'People often call dopamine the feel-good chemical.', 'start' => 127.06, 'end' => 129.96],
            ['text' => 'And the best rule I think is to use the 72 hour rule.', 'start' => 282.6, 'end' => 288.32],
            ['text' => 'You know, do you still want it?', 'start' => 324.26, 'end' => 326.94],
            ['text' => 'Buying things isn\'t inherently bad.', 'start' => 338.34, 'end' => 341.74],
        ],
    ],
    'M16' => [
        1 => [
            ['text' => 'I went to Dallas in April of this year.', 'start' => 12.44, 'end' => 15.72],
            ['text' => 'I had never seen a solar eclipse before, so I really wanted to go.', 'start' => 36.92, 'end' => 40.66],
            ['text' => 'We took the car from the airport to our apartment.', 'start' => 114.88, 'end' => 117.94],
            ['text' => 'We still got tickets, but I would just say, look ahead of time.', 'start' => 155.44, 'end' => 159.07],
            ['text' => 'I had never been to Texas, but I had a really fun time.', 'start' => 362.5, 'end' => 366.11],
        ],
        4 => [
            ['text' => 'And I invited my mother to go along with me.', 'start' => 40.68, 'end' => 42.74],
            ['text' => 'So it was a very quick flight.', 'start' => 85.2, 'end' => 87.14],
            ['text' => 'We ended up getting a car there.', 'start' => 101.83, 'end' => 104.35],
            ['text' => 'You can order your tickets online.', 'start' => 139.9, 'end' => 141.94],
            ['text' => 'We got to see a bunch of different art.', 'start' => 185.66, 'end' => 188.39],
            ['text' => 'If you are an art person, I would definitely recommend going.', 'start' => 236.69, 'end' => 240.97],
            ['text' => 'I think we spent a couple of hours at the museum.', 'start' => 269.99, 'end' => 272.07],
            ['text' => 'I like the city a lot.', 'start' => 366.04, 'end' => 367.17],
        ],
    ],
];
