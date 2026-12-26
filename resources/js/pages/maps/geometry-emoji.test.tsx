import { describe, expect, it } from "vitest";
import { featureIcon } from "./geometry";
import type { MapLayer } from "./types";

describe("featureIcon（priv8: グループの絵文字）", () => {
    const layers = new Map<number, MapLayer>([
        [1, { id: 1, icon: "🔥" } as MapLayer],
        [2, { id: 2, icon: null } as unknown as MapLayer],
    ]);
    const group = { id: 3, name: "センターキャンプ", emoji: "⛺" };

    it("場所のアイコンがあればそれ", () => {
        expect(featureIcon({ icon: "🚻", layerId: 1, group }, layers)).toBe(
            "🚻",
        );
    });
    it("無ければレイヤーのアイコン", () => {
        expect(featureIcon({ icon: "", layerId: 1, group }, layers)).toBe("🔥");
    });
    it("レイヤーにも無ければグループの絵文字", () => {
        expect(featureIcon({ icon: "", layerId: 2, group }, layers)).toBe("⛺");
        expect(featureIcon({ icon: "", layerId: null, group }, layers)).toBe(
            "⛺",
        );
    });
    it("グループも無ければ空", () => {
        expect(
            featureIcon({ icon: "", layerId: null, group: null }, layers),
        ).toBe("");
    });
});
