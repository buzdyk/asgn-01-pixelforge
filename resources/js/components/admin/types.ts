/**
 * The props of the admin report (ASGN-38). Each amount is an exact string of
 * Money::formatFull(), as the server sends it: the page prints it as given.
 */
export type ReportRange = { from: string; to: string };

export type ReportAmounts = {
    generations: number;
    charged: string;
    providerCost: string;
    profit: string;
};

export type ReportDay = ReportAmounts & { date: string };

export type ReportUserInfo = {
    id: number;
    name: string;
    email: string;
    anonymized: boolean;
};

export type ReportUserRow = ReportUserInfo & ReportAmounts;

export type ReportCharge = {
    generationId: string;
    completedAt: string;
    prompt: string;
    size: string;
    quality: string;
    charged: string;
    providerCost: string;
    profit: string;
};
