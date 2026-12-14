<?php

namespace App\Services\StudioVideo;

use App\Models\StudioVideoEffectPreset;

/**
 * RePro's own effect presets for photo clips. Each recipe tells the clip pipeline how to
 * build the shot:
 *  - startFrame: 'photo' uses the listing photo; 'generated' first edits the photo with startFramePrompt.
 *  - endFrame:   'photo' ends on the real listing photo; 'generated' ends on an edit (endFramePrompt);
 *                'none' lets the motion model finish freely. Any pinned end frame blocks linking.
 *  - model:      'start-end' (first + last frame) or 'image-to-video'.
 *  - camera:     'locked' keeps the frame still so only the subject moves.
 *  - styles:     optional looks of the same effect (id => name + the prompts it replaces); a clip picks one.
 */
final class EffectPresetDefinitions
{
    public const CATEGORIES = ['exterior_vfx', 'interior_vfx', 'motion'];

    public static function all(): array
    {
        $reveal = fn (string $start, string $motion, string $camera = 'free') => [
            'startFrame' => 'generated', 'startFramePrompt' => $start, 'endFrame' => 'photo',
            'motionPrompt' => $motion, 'model' => 'start-end', 'seconds' => 5, 'camera' => $camera,
        ];
        $overlay = fn (string $end, string $motion) => [
            'startFrame' => 'photo', 'endFrame' => 'generated', 'endFramePrompt' => $end,
            'motionPrompt' => $motion, 'model' => 'start-end', 'seconds' => 5, 'camera' => 'locked',
        ];
        $motion = fn (string $prompt, string $camera = 'locked') => [
            'startFrame' => 'photo', 'endFrame' => 'none', 'motionPrompt' => $prompt,
            'model' => 'image-to-video', 'seconds' => 5, 'camera' => $camera,
        ];
        // Text drops come in five materials; 'solid' is the default. The camera is left free so it can shake on impact.
        $signDrop = function (string $words) use ($overlay) {
            $styles = [
                'solid' => ['name' => 'Stone', 'endFramePrompt' => "Add huge chunky block letters of solid white stone with deep red sides, slightly sunk into the turf, reading \"{$words}\", standing upright low on the grass near the bottom of the image, entirely below the house, so the whole house stays fully visible above them, with contact shadows that match the photo's light. Change nothing else.", 'motionPrompt' => "Giant heavy stone block letters spelling {$words} plummet from the sky one after another and slam into the lawn with real weight. Each impact throws up dust, soil and grass and the letter rocks once before settling. The camera shakes briefly on each impact. The house does not change."],
                'metal' => ['name' => 'Steel', 'endFramePrompt' => "Add huge thick letters of solid, opaque brushed stainless steel with polished bevelled edges (heavy metal, not glass, not transparent), reading \"{$words}\", standing upright low on the grass near the bottom of the image, entirely below the house, so the whole house stays fully visible above them, with contact shadows that match the photo's light. Change nothing else.", 'motionPrompt' => "Massive solid steel letters spelling {$words} drop straight down from the sky, each letter upright and intact, and hit the lawn with a hard metallic clang. They bounce stiffly once, ring and settle in a straight row. Sunlight glints off the metal. The camera shakes briefly on each impact. The house does not change."],
                'rubber' => ['name' => 'Rubber', 'endFramePrompt' => "Add huge soft inflatable rubber letters in glossy bright red, rounded and bouncy, reading \"{$words}\", standing upright low on the grass near the bottom of the image, entirely below the house, so the whole house stays fully visible above them, with contact shadows that match the photo's light. Change nothing else.", 'motionPrompt' => "Big soft rubber letters spelling {$words} drop from the sky, squash flat as they hit the lawn, spring back and bounce high several times with clear squash and stretch, wobbling like jelly before they settle upright. The house does not change."],
                'wood' => ['name' => 'Wood', 'endFramePrompt' => "Add huge letters built from chunky natural oak timber with visible grain and joinery, reading \"{$words}\", standing upright low on the grass near the bottom of the image, entirely below the house, so the whole house stays fully visible above them, with contact shadows that match the photo's light. Change nothing else.", 'motionPrompt' => "Heavy oak timber letters spelling {$words} tumble down from the sky like giant wooden blocks, land on the lawn with a deep thud, knock against each other, throw up puffs of sawdust and settle upright. The house does not change."],
                'liquid' => ['name' => 'Water', 'endFramePrompt' => "Add huge letters made entirely of clear blue water, glossy and translucent, holding their shape with small droplets around them, reading \"{$words}\", standing upright low on the grass near the bottom of the image, entirely below the house, so the whole house stays fully visible above them, with contact shadows that match the photo's light. Change nothing else.", 'motionPrompt' => "A thick stream of clear water pours down from the sky and splashes onto the lawn. The splash rises and gathers itself into letters spelling {$words} made of rippling liquid water that hold their shape, with droplets falling away around them. The house does not change."],
            ];

            return ['camera' => 'free', 'styles' => $styles] + $overlay($styles['solid']['endFramePrompt'], $styles['solid']['motionPrompt']);
        };

        return [
            ['sky-lift-reveal', 'Sky Lift Reveal', 'exterior_vfx', ['exterior'], 'A helicopter lifts a giant white cloth away to unveil the home.', $reveal(
                'Cover the entire house in one huge smooth white fabric sheet draped over it like an unveiling, with four ropes rising from the corners of the sheet up to a helicopter hovering in the sky directly above the house. The whole helicopter is fully visible well inside the frame. The yard, trees and sky are unchanged.',
                'The helicopter climbs straight up, pulling the white fabric sheet up off the house by its ropes. The fabric billows, lifts clear of the roof and is carried up and out of the top of the frame with the helicopter, unveiling the house exactly as in the final frame.',
                'locked',
            )],
            ['blueprint-to-life', 'Blueprint to Life', 'exterior_vfx', ['exterior'], 'An architectural drawing fills with colour and becomes the home.', $reveal(
                'Convert this exact photo into a blue ink architectural line drawing on cream drafting paper. Trace every edge of the house, windows, doors, roof and landscaping exactly where it is, with identical framing, perspective and composition. Do not zoom out and do not redraw the house from another angle.',
                'The blue line drawing fills in with real colour and texture, the drawn lines becoming the real house, lawn and sky in place; nothing changes position or shape.',
                'locked',
            )],
            ['ground-up-build', 'Ground-Up Build', 'exterior_vfx', ['exterior'], 'The home rises from an empty lot, piece by piece.', $reveal(
                'Show the same lot with no house: bare graded soil and a concrete foundation outline, same trees and sky.',
                'Construction time-lapse of this exact house: a timber frame rises from the foundation, then walls, siding, roof and windows are added in place until the finished house stands exactly as in the final frame; the lot and trees do not change.',
                'locked',
            )],
            ['dawn-time-lapse', 'Dawn Time-Lapse', 'exterior_vfx', ['exterior'], 'Night turns to morning with sweeping shadows.', $reveal(
                'Make it pre-dawn blue hour: deep blue sky, warm interior lights glowing, no sun.',
                'Sunrise time-lapse: sky brightens, interior lights fade, long shadows sweep across the lawn.',
            )],
            ['day-to-dusk', 'Day to Dusk', 'exterior_vfx', ['exterior'], 'Daylight fades to dusk and the windows light up.', $overlay(
                'Turn this daytime photo into a twilight photo: deep blue and pink dusk sky, every window glowing with warm interior light, the porch light on. Keep the house, yard and framing exactly unchanged.',
                'Sunset time-lapse: the sky deepens from daylight through gold to dusk, shadows lengthen and fade, and the windows light up warmly one by one.',
            )],
            ['snow-melt', 'Snow Melt', 'exterior_vfx', ['exterior'], 'A snow-covered home thaws into a green lawn.', $reveal(
                'Make it deep winter: thick fresh snow covers the roof, lawn, shrubs and tree branches, and the sky is pale and overcast. Keep the house and framing exactly unchanged.',
                'Time-lapse thaw: the snow melts away from the roof, trees and lawn, the sky clears to blue and green grass and leaves return, until the scene matches the final frame.',
                'locked',
            )],
            ['front-door-welcome', 'Front Door Welcome', 'exterior_vfx', ['exterior'], 'The front door swings open in welcome.', $motion(
                'The front door swings all the way open inward within the first two seconds and stays open, warm light spilling out onto the steps; gentle push toward the entrance.', 'push-in',
            )],
            ['orbit-drop-in', 'Orbit Drop-In', 'exterior_vfx', ['exterior'], 'A drone drops from high above the neighbourhood down to the front of the home.', $reveal(
                'Show this same property from a drone very high above, looking almost straight down: the same house is small in the centre of the image, seen from above with its roof, lawn and driveway, surrounded by neighbouring streets, rooftops and trees. Same time of day, same sky colours and the same lighting as the photo. Photorealistic aerial photograph.',
                'One continuous, smooth drone descent in real footage: the camera drops from high above the house, tilting up as it comes down, and settles at ground level in front of the house exactly as in the final frame. Steady speed, no cuts, no morphing, the house and its surroundings stay the same throughout.',
            )],
            ['evening-fireworks', 'Evening Fireworks', 'exterior_vfx', ['exterior'], 'Fireworks burst in the sky above the home.', $overlay(
                'Add several large colourful fireworks bursting in the sky high above and behind the house. Keep the house, lawn, lighting and framing exactly unchanged.',
                'Firework rockets rise from far behind the house and burst high in the sky above the roof, sparkling and fading; nothing is launched from the lawn; the house and its lighting stay exactly as they are.',
            )],
            ['balloon-release', 'Balloon Release', 'exterior_vfx', ['exterior'], 'Colourful balloons rise into the sky behind the home.', $motion(
                'Dozens of colourful party balloons float up from behind the house and drift up into the sky, filling the upper part of the frame; the house and lawn stay exactly as they are.',
            )],
            ['puppy-dash', 'Puppy Dash', 'exterior_vfx', ['exterior'], 'A happy puppy runs up across the lawn.', $motion(
                'A golden retriever puppy bounds into the frame from the right in the foreground, close to the camera and large in the frame, runs playfully across the lawn with its ears flapping, then stops and looks at the camera with its tail wagging. Realistic fur, natural running gait, a soft shadow on the grass. The house does not change and the camera holds still.', 'free',
            )],
            ['lawn-bunny', 'Lawn Bunny', 'exterior_vfx', ['exterior'], 'A rabbit hops across the front lawn.', $motion(
                'A wild cottontail rabbit sits in the grass in the foreground, close to the camera and large in the frame. It nibbles the grass, twitches its ears and nose, then takes three natural hops across the lawn, its body stretching and landing with each hop, and sits up to look around. Realistic fur and a soft shadow on the grass. The house does not change and the camera holds still.', 'free',
            )],
            ['for-sale-drop', 'For Sale Drop', 'exterior_vfx', ['exterior'], '3D FOR SALE letters land on the lawn.', $signDrop('FOR SALE')],
            ['just-listed-drop', 'Just Listed Drop', 'exterior_vfx', ['exterior'], '3D JUST LISTED letters land on the lawn.', $signDrop('JUST LISTED')],
            ['open-house-drop', 'Open House Drop', 'exterior_vfx', ['exterior'], '3D OPEN HOUSE letters land on the lawn.', $signDrop('OPEN HOUSE')],
            ['sunlight-sweep', 'Sunlight Sweep', 'interior_vfx', ['interior'], 'Sunbeams and shadows glide across the room.', $motion(
                'Warm sunlight beams move slowly across the room, window shadows sliding over floor and walls; camera still.',
            )],
            ['lights-on', 'Lights On', 'interior_vfx', ['interior'], 'A dark room lights up, lamp by lamp.', $reveal(
                'Show this same room at night with every light switched off: dark, only faint blue moonlight from the window. The lamps and ceiling lights are visible but off. Keep the furniture, walls and framing exactly unchanged.',
                'The room goes from dark to lit: first the table lamps switch on, then the ceiling lights come on one after another. The room only ever gets brighter, smoothly, with no flicker and no dimming, until it is fully lit as in the final frame. Nothing else in the room moves or changes.',
                'locked',
            )],
            ['furniture-glide', 'Furniture Glide-In', 'interior_vfx', ['interior'], 'Furniture slides into place on its own.', $reveal(
                'Make this room completely empty: remove every piece of furniture including the sofa, armchair, tables, lamps, rug, plants, television stand and wall art. Only the bare floor, walls, windows and ceiling lights remain, exactly as they are.',
                'The room starts empty. One piece at a time, the furniture glides in smoothly across the floor from the left and right edges of the frame, as if on invisible rails, and stops precisely in place: the rug rolls out flat first, then the sofa slides in, then the armchair, then the coffee table, then the lamps and plants. Every piece is fully solid from the moment it enters the frame; nothing fades in or appears from nowhere.',
                'locked',
            )],
            ['staging-reveal', 'Staging Reveal', 'interior_vfx', ['interior'], 'An empty room furnishes itself.', $overlay(
                'Virtually stage this empty room with tasteful modern furniture, rug and decor that fit its size and light. Keep the architecture unchanged.',
                'Furniture and decor enter the frame and settle into place, turning the empty room into a styled one; camera still.',
            )],
            ['slow-glide', 'Slow Glide', 'motion', ['interior'], 'A smooth cinematic glide forward into the room.', $motion(
                'Smooth, steady cinematic dolly forward into the room at eye level, with gentle parallax between the furniture and the walls; nothing in the room moves or changes.', 'free',
            )],
            ['gentle-breeze', 'Gentle Breeze', 'motion', ['any'], 'Trees and plants sway softly in the wind.', $motion(
                'A steady breeze blows through the scene: every tree sways clearly, branches bend, leaves flutter and shimmer, the shrubs rustle, the grass ripples in travelling waves and small clouds drift across the sky. The house is perfectly still and the camera holds still.', 'free',
            )],
            ['live-tv', 'Live TV', 'motion', ['interior'], 'The camera moves in on the television as it plays a calm nature scene.', ['camera' => 'free'] + $overlay(
                'Move the camera in close to the television on the wall so the television fills about half of the frame, and turn it on: its screen shows a bright, vivid nature scene of a mountain lake. Same room, same wall, same television and mantel, photorealistic.',
                'The camera pushes in slowly and smoothly toward the television while it switches on and plays a moving nature scene of a mountain lake with drifting clouds. The room itself does not change.',
            )],
            ['running-tap', 'Running Tap', 'motion', ['interior'], 'Water flows from the faucet.', $motion(
                'Clear water runs smoothly from the faucet into the sink; camera still.',
            )],
            ['fireplace-glow', 'Fireplace Glow', 'motion', ['interior'], 'Flames flicker in the fireplace.', $motion(
                'Flames flicker naturally in the fireplace, casting a warm moving glow; camera still.',
            )],
            ['water-shimmer', 'Water Shimmer', 'motion', ['any'], 'Ripples move across pools and ponds.', $motion(
                'The pool water is alive: wind ripples travel across the whole surface, the reflections of the lights wobble and break up, bright caustic light patterns dance on the pool floor and small waves lap at the pool edge. The camera glides forward very slowly toward the pool.', 'free',
            )],
            ...EffectLibraryDefinitions::all(),
        ];
    }

    /** Upsert the definitions; enabled flags and sample assets set by staff are preserved. */
    public static function sync(): int
    {
        $definitions = self::all();
        foreach ($definitions as $order => [$slug, $name, $category, $scenes, $description, $recipe]) {
            $preset = StudioVideoEffectPreset::firstOrNew(['slug' => $slug]);
            $preset->fill([
                'name' => $name, 'category' => $category, 'description' => $description,
                'scene_types' => $scenes, 'recipe' => $recipe, 'sort_order' => $order,
            ]);
            $preset->exists || $preset->enabled = true;
            $preset->save();
        }

        return count($definitions);
    }
}
