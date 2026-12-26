import { describe, expect, it } from "vitest";
import {
    formAction,
    formCount,
    formDeadline,
    formIdOf,
    type FormCardData,
} from "./priv8-form-links";

const origin = "https://priv8.example.jp";
const card = (over: Partial<FormCardData> = {}): FormCardData => ({
    id: 3,
    title: "忘年会",
    status: "open",
    closesAt: null,
    responses: 0,
    limit: null,
    full: false,
    answered: false,
    canAnswer: true,
    mine: false,
    ...over,
});

describe("formIdOf", () => {
    it("reads only our own /forms/{id}", () => {
        expect(formIdOf("https://priv8.example.jp/forms/12", origin)).toBe(12);
        expect(formIdOf("/forms/12/", origin)).toBe(12);
        expect(
            formIdOf("https://other.example.jp/forms/12", origin),
        ).toBeNull();
        expect(formIdOf("/forms/12/edit", origin)).toBeNull();
        expect(formIdOf("/forms/12?x=1", origin)).toBeNull();
        expect(formIdOf("/forms", origin)).toBeNull();
    });
});

describe("formDeadline / formAction", () => {
    it("says the deadline and what the viewer can do", () => {
        expect(
            formDeadline(
                card({ closesAt: "2026-12-25T18:00:00+09:00" }),
                new Date("2026-12-23T00:00:00+09:00"),
            ),
        ).toMatch(/12\/25 \d\d:00 まで/);
        expect(formDeadline(card({ status: "closed" }))).toBe("締め切りました");
        expect(formDeadline(card())).toBeNull();
        expect(formAction(card())).toBe("答える");
        expect(formAction(card({ answered: true }))).toBe("回答済み（直す）");
        expect(formAction(card({ answered: true, canAnswer: false }))).toBe(
            "回答済み",
        );
        expect(formAction(card({ mine: true }))).toBe("作ったアンケート");
    });

    it("says how many places are left, and when they are gone", () => {
        expect(formCount(card({ responses: 3 }))).toBe("回答 3件");
        expect(formCount(card({ responses: 3, limit: 20 }))).toBe(
            "先着 20人（あと 17人）",
        );
        const full = card({
            responses: 20,
            limit: 20,
            full: true,
            status: "closed",
        });
        expect(formDeadline(full)).toBe("定員に達しました");
        expect(formCount(full)).toBe("回答 20件");
    });
});
