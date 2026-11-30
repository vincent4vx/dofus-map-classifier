<?php

declare(strict_types=1);

namespace MapClassifier\Sprite\Service;

use Arakne\MapParser\Parser\Cell;
use MapClassifier\Map\Exception\RenderException;
use MapClassifier\Map\Model\CellCentres;
use MapClassifier\Map\Model\CellGrid;
use MapClassifier\Map\Model\CellOffset;
use MapClassifier\Map\Model\MapFile;
use MapClassifier\Map\Model\PreferredPath;
use MapClassifier\Map\Model\WaterCells;
use MapClassifier\Map\Service\MapImageRenderer;
use MapClassifier\Sprite\Model\Layer;
use MapClassifier\Sprite\Model\MapSprites;
use MapClassifier\Sprite\Model\Orientation;
use MapClassifier\Sprite\Model\OrientedSprite;

use function count;

/**
 * Extract the sprites used by a map, with their usage (cells per layer, slopes, movements, distance to the preferred path, neighbors…)
 */
final readonly class MapSpriteExtractor
{
    public function __construct(
        /** Used to load the maps */
        private MapImageRenderer $maps,
        /**
         * Neighbors are searched up to this number of cells on each axis of the grid
         * Large sprites (walls…) cover several cells: their parts are repeated every few cells
         */
        private int $neighborsRadius = 4,
    ) {}

    /**
     * @throws RenderException When the map cannot be loaded
     */
    /**
     * @param array<int, true> $waterGrounds Ground sprites (and backgrounds) drawing water, indexed by id: the objects on a map with water
     *     are located relative to it (see {@see \MapClassifier\Sprite\Model\ShoreContext})
     */
    public function extract(MapFile $map, array $waterGrounds = []): MapSprites
    {
        $loaded = $this->maps->load($map);

        $sprites = new MapSprites();
        $grid = CellGrid::of($loaded);

        if ($loaded->background > 0) {
            // The background shows through the active cells without ground: the closest one to the center is its example of use
            $bare = null;

            foreach ($loaded->cells as $cellId => $cell) {
                if ($cell->active && $cell->ground->number <= 0 && ($bare === null || $grid->distanceToCenter($cellId) < $bare[1])) {
                    $bare = [$cellId, $grid->distanceToCenter($cellId)];
                }
            }

            $sprites->addCell(Layer::Background, $loaded->background, cellId: $bare[0] ?? null, centerDistance: $bare[1] ?? 0.0);
        }

        $path = PreferredPath::of($loaded, $grid);
        $sprites->hasPreferredPath = $path->exists();
        $sprites->cells = count($loaded->cells);
        $centres = CellCentres::of($loaded);
        $water = WaterCells::of($loaded, $grid, $waterGrounds);

        foreach ($loaded->cells as $cellId => $cell) {
            if ($cell->active) {
                $sprites->addActiveCell($cell->ground->number <= 0, $cellId);
            }

            foreach ([Layer::Ground, Layer::Layer1, Layer::Layer2] as $layer) {
                $object = $layer->object($cell);

                if ($object !== null && $object->number > 0) {
                    // Flat ground has the slope 1 (0 is not valid)
                    $sloped = $layer === Layer::Ground && $cell->ground->slope > 1;
                    $orientation = Orientation::of($object);
                    $sprites->addCell($layer, $object->number, $sloped, $cell->movement, $cellId, $grid->distanceToCenter($cellId), $orientation, $path->distance($cellId));
                    $sprites->addNeighbors($layer, $object->number, $orientation, $this->neighbors($loaded->cells, $grid, $cellId, $layer));

                    if ($layer !== Layer::Ground && $water->exists()) {
                        $fill = $water->fill($cellId);
                        $sprites->addShore($layer, $object->number, $fill, $fill !== null ? $water->landAround($cellId) : [], $fill === null ? $water->waterAround($cellId) : []);
                    }

                    // The objects overflow their cell: the cells under them give how much of the map they cover
                    if ($layer !== Layer::Ground && ($box = $this->maps->spriteBox($loaded, $cellId, $object)) !== null) {
                        $sprites->addCover($layer, $object->number, $centres->under($box));
                    }
                }
            }
        }

        return $sprites;
    }

    /**
     * Sprites on the cells around, on the given layer, up to {@see $neighborsRadius} cells on each axis
     *
     * @param array<int, Cell> $cells
     * @return array<string, OrientedSprite> Indexed by {@see CellOffset::key()}
     */
    private function neighbors(array $cells, CellGrid $grid, int $cellId, Layer $layer): array
    {
        [$x, $y] = $grid->coordinates($cellId);
        $neighbors = [];

        for ($dx = -$this->neighborsRadius; $dx <= $this->neighborsRadius; ++$dx) {
            for ($dy = -$this->neighborsRadius; $dy <= $this->neighborsRadius; ++$dy) {
                if (($dx === 0 && $dy === 0) || ($neighborId = $grid->cellId($x + $dx, $y + $dy)) === null) {
                    continue;
                }

                $object = $layer->object($cells[$neighborId]);

                if ($object !== null && $object->number > 0) {
                    $neighbors[new CellOffset($dx, $dy)->key()] = new OrientedSprite($object->number, Orientation::of($object));
                }
            }
        }

        return $neighbors;
    }
}
