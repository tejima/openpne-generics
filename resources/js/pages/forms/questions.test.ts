import assert from "node:assert/strict";
import { test } from "node:test";
import {
    answerText,
    changeType,
    duplicate,
    isFull,
    missingRequired,
    move,
    newQuestion,
    nextOptionLabel,
    toLimit,
} from "./questions.ts";

test("種類を変えると、選択肢どうしでは選択肢を引き継ぎ、ほかでは落とす", () => {
    const q = {
        ...newQuestion("checkbox", "a"),
        options: ["赤", "青"],
        other: true,
    };
    assert.deepEqual(
        [changeType(q, "choice").options, changeType(q, "choice").other],
        [["赤", "青"], true],
    );
    assert.equal(changeType(q, "dropdown").other, false);
    assert.equal(changeType(q, "short").options, undefined);
    assert.equal(changeType(q, "scale").max, 5);
    assert.equal(
        changeType({ ...q, required: true }, "section").required,
        false,
    );
});

test("並べ替えとコピー", () => {
    assert.deepEqual(move([1, 2, 3], 0, 2), [2, 3, 1]);
    assert.deepEqual(move([1, 2, 3], 0, -1), [1, 2, 3]);
    const list = [newQuestion("short", "a"), newQuestion("choice", "b")];
    const next = duplicate(list, 1, "c");
    assert.deepEqual(
        next.map((q) => q.id),
        ["a", "b", "c"],
    );
    next[2]?.options?.push("x");
    assert.deepEqual(list[1]?.options, ["選択肢 1"]);
});

test("新しい選択肢の名前は重ならない", () => {
    assert.equal(nextOptionLabel(["選択肢 1"]), "選択肢 2");
    assert.equal(nextOptionLabel(["選択肢 2", "b"]), "選択肢 3");
});

test("必須で空の質問を探す", () => {
    const qs = [
        { ...newQuestion("short", "a"), required: true },
        { ...newQuestion("checkbox", "b"), required: true, other: true },
        { ...newQuestion("short", "c"), required: false },
    ];
    assert.deepEqual(
        missingRequired(qs, { answers: { a: "x", b: [] }, other: {} }),
        ["b"],
    );
    assert.deepEqual(
        missingRequired(qs, { answers: { a: "x" }, other: { b: "ほか" } }),
        [],
    );
});

test("一人の回答を一行にする", () => {
    const q = {
        ...newQuestion("checkbox", "b"),
        options: ["赤", "青"],
        other: true,
    };
    assert.equal(
        answerText(q, { b: ["赤", "青"] }, { b: "緑" }),
        "赤、青、その他: 緑",
    );
});

test("先着の人数の欄は、空・0・字なら決めない。達したら締め切り", () => {
    assert.deepEqual(
        ["", "0", "-3", "abc", "20", "2.9"].map(toLimit),
        [null, null, null, null, 20, 2],
    );
    assert.equal(isFull(null, 99), false);
    assert.equal(isFull(20, 19), false);
    assert.equal(isFull(20, 20), true);
});
