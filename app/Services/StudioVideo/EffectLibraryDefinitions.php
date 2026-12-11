<?php

namespace App\Services\StudioVideo;

/** Additional effects for the existing video editor, using the same catalog and clip timeline. */
final class EffectLibraryDefinitions
{
    public static function all(): array
    {
        $render = fn (string $sourceHint, array $input = [], bool $illustrative = false) => [
            'renderMode' => 'render', 'sourceHint' => $sourceHint, 'input' => $input, 'illustrative' => $illustrative,
        ];
        $ai = fn (string $sourceHint, string $motion, bool $illustrative = false, string $camera = 'locked') => [
            'renderMode' => 'ai', 'sourceHint' => $sourceHint, 'illustrative' => $illustrative, 'blocksLinking' => true,
            'startFrame' => 'photo', 'endFrame' => 'none', 'model' => 'image-to-video', 'seconds' => 5, 'camera' => $camera,
            'motionPrompt' => $motion.' Preserve the original architecture, fixtures, finishes, and view. Animate only the described subject when visible.',
        ];
        $anchor = ['anchor' => 'optional'];
        $betweenAnchors = ['anchor' => 'optional', 'endAnchor' => 'optional'];
        $pair = ['referenceCount' => 1];
        $triple = ['referenceCount' => 2];

        $collections = [
            'Camera and framing' => [
                ['facade-push-in', 'Façade Push-In', 'motion', ['exterior'], 'Move toward the front of the home with a short, steady push.', $render(
                    'Choose a wide exterior with room around the façade.', $anchor,
                )],
                ['room-reveal-pullback', 'Room Reveal Pullback', 'motion', ['interior'], 'Start close and pull back to reveal the photographed room.', $render(
                    'Choose a wide room photo with a clear focal point.', $anchor,
                )],
                ['kitchen-island-slider', 'Kitchen Island Slider', 'motion', ['interior'], 'Slide along the photographed edge of a kitchen island.', $render(
                    'Choose a wide kitchen photo with the island edge visible.', $betweenAnchors,
                )],
                ['double-height-tilt', 'Double-Height Tilt', 'motion', ['interior'], 'Travel upward from the lower level to the visible ceiling.', $render(
                    'Choose one photo showing both floor and ceiling.', $betweenAnchors,
                )],
                ['foreground-parallax', 'Foreground Parallax', 'motion', ['any'], 'Give a foreground detail and the property behind it a subtle sense of depth.', $ai(
                    'Choose a photo with a distinct foreground edge and a clear property behind it.',
                    'Make a restrained lateral camera slide with slight parallax between the existing foreground and background. Keep within the photographed coverage and retain the original perspective.',
                    camera: 'free',
                )],
                ['window-view-focus', 'Window View Focus', 'motion', ['interior'], 'Bring the real view through a window into focus.', $render(
                    'Choose an interior where the view through the glass is already visible.', $anchor,
                )],
                ['overhead-drift', 'Overhead Drift', 'motion', ['exterior'], 'Drift gently across a real overhead property photo.', $render(
                    'Choose a real aerial photo with room around the property.', $anchor,
                )],
            ],
            'Outdoor living' => [
                ['driveway-arrival', 'Driveway Arrival', 'exterior_vfx', ['exterior'], 'Follow the visible driveway toward the home.', $render(
                    'Choose a wide exterior showing the driveway and its destination.', $betweenAnchors,
                )],
                ['drone-to-curb-match', 'Drone-to-Curb Match', 'exterior_vfx', ['exterior'], 'Cut from a real aerial photo to a street-level view of the same property.', $render(
                    'Start with an aerial photo and choose a street-level reference of the same home.', $pair + $betweenAnchors,
                )],
                ['cloud-shadow-pass', 'Cloud Shadow Pass', 'exterior_vfx', ['exterior'], 'A soft cloud shadow drifts across the scene.', $render(
                    'Choose a daylight exterior with open areas of lawn, siding, or pavement.',
                )],
                ['porch-swing', 'Porch Swing', 'exterior_vfx', ['exterior'], 'Gently rock a visible porch swing on its existing supports.', $ai(
                    'Choose a porch photo with the swing and its hanging points visible.',
                    'Rock the existing porch swing forward and backward in a small, natural arc around its original hanging points. Keep the porch and supports stationary.',
                )],
                ['fountain-flow', 'Fountain Flow', 'exterior_vfx', ['exterior'], 'Animate water flowing through an existing outdoor fountain.', $ai(
                    'Choose a photo clearly showing the fountain and basin.',
                    'Animate a small flow of clear water from the existing fountain outlet into its original basin. Keep the basin and surrounding surfaces unchanged.',
                )],
                ['deck-awning', 'Deck Awning', 'exterior_vfx', ['exterior'], 'Illustrate an existing retractable awning extending over the deck.', $ai(
                    'Choose a photo with the existing retractable awning and its hardware already visible.',
                    'Show the existing retractable awning slowly extending from the original mounting point, keeping its current material, color, and alignment.',
                    illustrative: true,
                )],
                ['garage-close', 'Garage Close', 'exterior_vfx', ['exterior'], 'Illustrate a partly open garage door gently closing.', $ai(
                    'Choose a photo with an existing garage door already partly open.',
                    'Lower the existing partly open garage door along its original tracks until closed. Keep the same door panels, frame, driveway, and façade.',
                    illustrative: true,
                )],
            ],
            'Interior and atmosphere' => [
                ['sheer-curtain-drift', 'Sheer Curtain Drift', 'interior_vfx', ['interior'], 'A visible sheer curtain gently moves at the window.', $ai(
                    'Choose a room with sheer curtains already visible.',
                    'Move only the bottom of the existing sheer curtain gently in a small breath of air. Keep the curtain rod, window edges, and exterior view fixed.',
                )],
                ['blind-tilt', 'Blind Tilt', 'interior_vfx', ['interior'], 'Illustrate visible blind slats adjusting their angle.', $ai(
                    'Choose a window with visible tilting slats and keep any exterior view in the original image.',
                    'Rotate the existing blind slats slightly in place, preserving their number and material. Hold the window frame and already visible outdoor view fixed.',
                    illustrative: true,
                )],
                ['ceiling-fan-start', 'Ceiling Fan Start', 'interior_vfx', ['interior'], 'Spin a visible ceiling fan around its fixed hub.', $ai(
                    'Choose a room photo with the whole fan, including its hub, visible.',
                    'Start the existing ceiling fan at a slow speed. Rotate only its original blades around the fixed hub, preserving their count, size, and finish.',
                )],
                ['soft-close-drawer', 'Soft-Close Drawer', 'interior_vfx', ['interior'], 'Illustrate an existing partly open drawer sliding closed.', $ai(
                    'Choose a photo with the drawer already partly open.',
                    'Slide the existing partly open drawer straight inward until flush. Preserve its cabinet, handle, material, and adjacent surfaces.',
                    illustrative: true,
                )],
                ['vinyl-spin', 'Vinyl Spin', 'interior_vfx', ['interior'], 'Spin an existing record on a visible turntable.', $ai(
                    'Choose a close view of an existing turntable holding a vinyl record.',
                    'Rotate only the existing vinyl record around its center spindle. Keep the turntable, tonearm, and photographed room fixed.',
                )],
                ['rain-on-glass', 'Rain on Glass', 'interior_vfx', ['interior'], 'Illustrated raindrops travel down the foreground glass.', $render(
                    'Choose a large window with a distinct view through the glass.', $anchor, illustrative: true,
                )],
                ['coffee-steam', 'Coffee Steam', 'interior_vfx', ['interior'], 'A small curl of illustrated steam rises from a visible cup.', $ai(
                    'Choose a photo with a mug or cup already visible.',
                    'Add only a thin, translucent curl of steam rising from the existing mug and dissipating naturally. Keep the cup, countertop, and scene fixed.',
                    illustrative: true,
                )],
            ],
            'Property details' => [
                ['finish-light', 'Finish Light', 'motion', ['any'], 'A restrained highlight draws attention to the photographed finish.', $render(
                    'Choose a close photo of wood, stone, tile, or another textured finish.', $anchor,
                )],
                ['pattern-study', 'Pattern Study', 'motion', ['any'], 'Glide across the original pattern in tile, wood, or textiles.', $render(
                    'Choose a close photo with an existing repeat pattern.', $anchor,
                )],
                ['feature-pin', 'Feature Pin', 'motion', ['any'], 'Pin a short label to a feature visible in the photo.', $render(
                    'Pick the visible feature and write the label you want shown.', ['anchor' => 'required', 'label' => 'required'],
                )],
                ['roofline-trace', 'Roofline Trace', 'exterior_vfx', ['exterior'], 'Trace the visible roofline with an animated outline.', $render(
                    'Choose an exterior with a clear roofline, then place points along that edge.', ['pathMinPoints' => 2],
                )],
                ['floor-plan-locator', 'Floor-Plan Locator', 'motion', ['any'], 'Show where the photographed view sits on a supplied floor plan.', $render(
                    'Choose an approved floor plan from this project and place the marker on the plan.', $pair + ['anchor' => 'required'],
                )],
                ['finish-triptych', 'Finish Triptych', 'motion', ['any'], 'Show three actual material and finish photos in one composition.', $render(
                    'Choose two more finish photos from the same project.', $triple,
                )],
                ['palette-swatches', 'Palette Swatches', 'motion', ['any'], 'Present swatches inspired by the visible colors in the photo.', $render(
                    'Choose a photo with a clear materials or color palette.',
                )],
            ],
            'Cuts and transitions' => [
                ['architectural-match-cut', 'Architectural Match Cut', 'motion', ['any'], 'Align a visible feature across two photos for a deliberate cut.', $render(
                    'Choose two photos with the same visual motif, then optionally mark the matching feature in both.', $pair + $betweenAnchors,
                )],
                ['foreground-wipe', 'Foreground Wipe', 'motion', ['any'], 'Use a visible foreground edge to reveal a second real photo.', $render(
                    'Choose a follow-up photo and optionally mark an edge on the first photo.', $pair + $betweenAnchors,
                )],
                ['doorway-cut', 'Doorway Cut', 'motion', ['interior'], 'Cut through an existing doorway to a photograph of the next room.', $render(
                    'Choose a visible doorway first and a real photo of the next room as the reference.', $pair + $anchor,
                )],
                ['whip-cut', 'Whip Cut', 'motion', ['any'], 'Use a quick editorial pan to cut between two real photos.', $render(
                    'Choose a second photo from the same project.', $pair,
                )],
                ['dual-angle-split', 'Dual-Angle Split', 'motion', ['any'], 'Show two existing angles in a split-screen composition.', $render(
                    'Choose a second angle of the same feature or space.', $pair,
                )],
                ['freeze-and-resume', 'Freeze and Resume', 'motion', ['any'], 'Pause the camera move on a detail, then continue.', $render(
                    'Choose a photo with a clear focal point.', $anchor,
                )],
                ['shutter-burst', 'Shutter Burst', 'motion', ['any'], 'Give three real photos a quick editorial sequence.', $render(
                    'Choose two additional photos to appear after the first.', $triple,
                )],
            ],
            'Creative treatments' => [
                ['staging-compare', 'Staging Compare', 'motion', ['interior'], 'Compare an original room photo with a supplied staging image.', $render(
                    'Choose a matching image of the same room; the comparative view is marked as virtual staging.', $pair, illustrative: true,
                )],
                ['renovation-concept-reveal', 'Renovation Concept Reveal', 'motion', ['any'], 'Reveal a supplied renovation concept beside the original photo.', $render(
                    'Choose an approved concept image with matching framing; the result is marked as a concept.', $pair, illustrative: true,
                )],
                ['lot-boundary-overlay', 'Lot Boundary Overlay', 'exterior_vfx', ['exterior'], 'Place an illustrative boundary on a real aerial photo.', $render(
                    'Choose a real aerial photo and use an approved property reference to place the boundary points.',
                    ['pathMinPoints' => 3],
                    illustrative: true,
                )],
                ['magazine-cover-reveal', 'Magazine Cover Reveal', 'motion', ['any'], 'Reveal the photo as the cover of a listing feature.', $render(
                    'Choose a hero photo and optionally supply your cover title.', ['label' => 'optional'], illustrative: true,
                )],
                ['tilt-shift-miniature', 'Tilt-Shift Miniature', 'motion', ['exterior'], 'Give a real elevated photo a stylized miniature look.', $render(
                    'Choose an elevated exterior with clear foreground and background.', illustrative: true,
                )],
                ['paper-cutout', 'Paper Cutout', 'motion', ['any'], 'Layer three real photos in an animated paper collage.', $render(
                    'Choose two other photos from the project to layer with the first.', $triple, illustrative: true,
                )],
                ['key-handover', 'Key Handover', 'motion', ['any'], 'Add a graphic key and an optional line of copy over the photo.', $render(
                    'Choose a suitable listing photo and supply any caption you want shown.', ['label' => 'optional'], illustrative: true,
                )],
            ],
        ];

        $effects = [];
        foreach ($collections as $collection => $definitions) {
            foreach ($definitions as [$slug, $name, $category, $scenes, $description, $recipe]) {
                $effects[] = [$slug, $name, $category, $scenes, $description, $recipe + ['collection' => $collection]];
            }
        }

        return $effects;
    }
}
