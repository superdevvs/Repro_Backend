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
        // The camera is left free so it can shake on each impact.
        $signDrop = fn (string $words) => ['camera' => 'free'] + $overlay(
            "Add huge, chunky, heavy three-dimensional block letters reading \"{$words}\" standing upright on the lawn in front of the house, bright white faces with deep red sides, slightly sunk into the turf, with strong contact shadows that match the photo's light. The letters are large, about a third of the width of the image per word. Change nothing else.",
            "Giant heavy 3D block letters spelling {$words} plummet fast from the sky one after another and slam into the lawn with real weight. Every impact throws up a burst of dust, soil and grass, the ground visibly jolts, and the letter bounces once and rocks before settling. The camera is fixed but shakes briefly on each impact. The house does not change.",
        );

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
            ['orbit-drop-in', 'Orbit Drop-In', 'exterior_vfx', ['exterior'], 'Dives from orbit straight down to the property.', $reveal(
                'Replace the whole image with a realistic satellite photograph looking straight down from high orbit over a green inland region of towns, roads, forests and fields with scattered clouds. No house or building is shown close up.',
                'One seamless fast camera dive from orbit straight down through the clouds toward a neighbourhood, the ground rushing closer, then levelling out in front of the house in the final frame.',
            )],
            ['evening-fireworks', 'Evening Fireworks', 'exterior_vfx', ['exterior'], 'Fireworks burst in the sky above the home.', $overlay(
                'Add several large colourful fireworks bursting in the sky high above and behind the house. Keep the house, lawn, lighting and framing exactly unchanged.',
                'Firework rockets rise from far behind the house and burst high in the sky above the roof, sparkling and fading; nothing is launched from the lawn; the house and its lighting stay exactly as they are.',
            )],
            ['balloon-release', 'Balloon Release', 'exterior_vfx', ['exterior'], 'Colourful balloons rise into the sky behind the home.', $motion(
                'Dozens of colourful party balloons float up from behind the house and drift up into the sky, filling the upper part of the frame; the house and lawn stay exactly as they are.',
            )],
            ['puppy-dash', 'Puppy Dash', 'exterior_vfx', ['exterior'], 'A happy puppy runs across the yard to the home.', $motion(
                'A golden retriever puppy runs joyfully across the front yard toward the house; camera still.',
            )],
            ['lawn-bunny', 'Lawn Bunny', 'exterior_vfx', ['exterior'], 'A rabbit hops across the front lawn.', $motion(
                'A brown rabbit hops across the lawn in the foreground, close to the camera and clearly visible, then pauses and looks around; camera still.',
            )],
            ['for-sale-drop', 'For Sale Drop', 'exterior_vfx', ['exterior'], '3D FOR SALE letters land on the lawn.', $signDrop('FOR SALE')],
            ['just-listed-drop', 'Just Listed Drop', 'exterior_vfx', ['exterior'], '3D JUST LISTED letters land on the lawn.', $signDrop('JUST LISTED')],
            ['open-house-drop', 'Open House Drop', 'exterior_vfx', ['exterior'], '3D OPEN HOUSE letters land on the lawn.', $signDrop('OPEN HOUSE')],
            ['sunlight-sweep', 'Sunlight Sweep', 'interior_vfx', ['interior'], 'Sunbeams and shadows glide across the room.', $motion(
                'Warm sunlight beams move slowly across the room, window shadows sliding over floor and walls; camera still.',
            )],
            ['lights-on', 'Lights On', 'interior_vfx', ['interior'], 'A dark room lights up, lamp by lamp.', $reveal(
                'Show this same room at night with every light switched off: dark, only faint blue moonlight from the window. Keep the furniture, walls and framing exactly unchanged.',
                'The ceiling lights and lamps switch on one after another, each one brightening its part of the room, until the room is fully lit as in the final frame.',
                'locked',
            )],
            ['furniture-glide', 'Furniture Glide-In', 'interior_vfx', ['interior'], 'Furniture slides into place on its own.', $reveal(
                'Remove all furniture, rugs and decor from this room, leaving the empty room with identical walls, floor and windows.',
                'The room starts empty. Furniture slides in across the floor from outside the frame one piece at a time: the rug first, then the sofa, the chair and the table. Every piece is a solid rigid object that keeps its shape and stops exactly where it stands in the final frame.',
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
                'Trees, shrubs and tall plants sway gently in a soft breeze; everything else still; camera still.',
            )],
            ['live-tv', 'Live TV', 'motion', ['interior'], 'The television plays a calm nature scene.', $overlay(
                'Turn the television on: its screen shows a bright, vivid nature scene of a mountain lake. Change nothing else in the room.',
                'The television switches on and plays a moving nature scene of a mountain lake with drifting clouds; the rest of the room is perfectly still.',
            )],
            ['running-tap', 'Running Tap', 'motion', ['interior'], 'Water flows from the faucet.', $motion(
                'Clear water runs smoothly from the faucet into the sink; camera still.',
            )],
            ['fireplace-glow', 'Fireplace Glow', 'motion', ['interior'], 'Flames flicker in the fireplace.', $motion(
                'Flames flicker naturally in the fireplace, casting a warm moving glow; camera still.',
            )],
            ['water-shimmer', 'Water Shimmer', 'motion', ['any'], 'Ripples move across pools and ponds.', $motion(
                'Small ripples move across the water surface with sparkling reflections; camera still.',
            )],
        ];
    }

    /** Upsert the definitions; enabled flags and sample assets set by staff are preserved. */
    public static function sync(): int
    {
        foreach (self::all() as $order => [$slug, $name, $category, $scenes, $description, $recipe]) {
            $preset = StudioVideoEffectPreset::firstOrNew(['slug' => $slug]);
            $preset->fill([
                'name' => $name, 'category' => $category, 'description' => $description,
                'scene_types' => $scenes, 'recipe' => $recipe, 'sort_order' => $order,
            ]);
            $preset->exists || $preset->enabled = true;
            $preset->save();
        }

        return count(self::all());
    }
}
