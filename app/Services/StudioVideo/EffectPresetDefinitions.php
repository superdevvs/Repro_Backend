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
        $signDrop = fn (string $words) => $overlay(
            "Add large glossy three-dimensional letters reading \"{$words}\" standing upright on the front lawn, casting soft shadows, matching the photo's light. Change nothing else.",
            "Bold 3D letters spelling {$words} fall from above and land on the lawn with a small bounce; the house and camera stay perfectly still.",
        );

        return [
            ['sky-lift-reveal', 'Sky Lift Reveal', 'exterior_vfx', ['exterior'], 'A helicopter lifts a giant white cloth away to unveil the home.', $reveal(
                'Cover the entire house in one huge smooth white fabric sheet tied with ropes, the yard and sky unchanged.',
                'A helicopter overhead pulls the fabric sheet up and away, revealing the house underneath; slow cinematic upward drift.',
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
            ['front-door-welcome', 'Front Door Welcome', 'exterior_vfx', ['exterior'], 'The front door swings open in welcome.', $motion(
                'The front door slowly swings open inward, warm light spilling out; gentle push toward the entrance.', 'push-in',
            )],
            ['orbit-drop-in', 'Orbit Drop-In', 'exterior_vfx', ['exterior'], 'Dives from orbit straight down to the property.', $reveal(
                'Replace the whole image with a realistic satellite photograph looking straight down from high orbit over a green inland region of towns, roads, forests and fields with scattered clouds. No house or building is shown close up.',
                'One seamless fast camera dive from orbit straight down through the clouds toward a neighbourhood, the ground rushing closer, then levelling out in front of the house in the final frame.',
            )],
            ['evening-fireworks', 'Evening Fireworks', 'exterior_vfx', ['exterior'], 'Fireworks burst in the sky above the home.', $overlay(
                'Add several large colourful fireworks bursting in the sky high above and behind the house. Keep the house, lawn, lighting and framing exactly unchanged.',
                'Firework rockets rise from far behind the house and burst high in the sky above the roof, sparkling and fading; nothing is launched from the lawn; the house and its lighting stay exactly as they are.',
            )],
            ['puppy-dash', 'Puppy Dash', 'exterior_vfx', ['exterior'], 'A happy puppy runs across the yard to the home.', $motion(
                'A golden retriever puppy runs joyfully across the front yard toward the house; camera still.',
            )],
            ['lawn-bunny', 'Lawn Bunny', 'exterior_vfx', ['exterior'], 'A rabbit hops across the front lawn.', $motion(
                'A small brown rabbit hops across the front lawn and pauses; camera still.',
            )],
            ['for-sale-drop', 'For Sale Drop', 'exterior_vfx', ['exterior'], '3D FOR SALE letters land on the lawn.', $signDrop('FOR SALE')],
            ['just-listed-drop', 'Just Listed Drop', 'exterior_vfx', ['exterior'], '3D JUST LISTED letters land on the lawn.', $signDrop('JUST LISTED')],
            ['open-house-drop', 'Open House Drop', 'exterior_vfx', ['exterior'], '3D OPEN HOUSE letters land on the lawn.', $signDrop('OPEN HOUSE')],
            ['sunlight-sweep', 'Sunlight Sweep', 'interior_vfx', ['interior'], 'Sunbeams and shadows glide across the room.', $motion(
                'Warm sunlight beams move slowly across the room, window shadows sliding over floor and walls; camera still.',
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
