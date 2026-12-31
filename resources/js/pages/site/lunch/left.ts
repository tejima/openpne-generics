/** 締め切りまでの分。1 分を切っても「あと 0 分」とは言わない */
export const minutesLeft = (closesAt: string, now: number): number => Math.max(1, Math.ceil((Date.parse(closesAt) - now) / 60_000));
