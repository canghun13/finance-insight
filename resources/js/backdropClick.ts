type Point = { x: number; y: number };
type Bounds = { left: number; right: number; top: number; bottom: number };

function outside(point: Point, bounds: Bounds): boolean {
    return point.x < bounds.left || point.x > bounds.right || point.y < bounds.top || point.y > bounds.bottom;
}

// A native dialog's backdrop targets the dialog itself, as does its empty padding.
export function createBackdropClickGuard() {
    let start: Point | null = null;
    return {
        pointerDown(point: Point, bounds: Bounds, isDialog: boolean, primary: boolean) {
            start = isDialog && primary && outside(point, bounds) ? point : null;
        },
        click(point: Point, bounds: Bounds, isDialog: boolean): boolean {
            const initial = start;
            start = null;
            return initial !== null && isDialog && outside(point, bounds)
                && Math.hypot(point.x - initial.x, point.y - initial.y) <= 10;
        },
        cancel() { start = null; },
    };
}
