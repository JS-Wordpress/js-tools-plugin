export const profileLimits = { displayName: 100, roleTitle: 100, bio: 500 } as const;

// Match the server's Unicode code-point limits, not HTML maxlength's UTF-16 units.
export function codePointLength(value: string): number {
	return Array.from(value).length;
}

export function profileWithinLimits(draft: Record<keyof typeof profileLimits, string>): boolean {
	return (Object.keys(profileLimits) as Array<keyof typeof profileLimits>)
		.every((field) => codePointLength(draft[field]) <= profileLimits[field]);
}
