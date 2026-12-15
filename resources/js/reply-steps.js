// What a step of a reply's history did, by the state it left the reply in. Shared by the reviews page
// and the history of reviews no longer stored, so a step reads the same on both
export const stepsTaken = {
    draft: 'Saved as a draft',
    submitted: 'Submitted for approval',
    approved: 'Approved',
    posted: 'Sent to Google',
    rejected: 'Sent, then rejected by Google',
    returned: 'Returned to draft',
    deleted: 'Deleted from Google',
    changed: 'Changed on Google, outside this add-on,',
    superseded: 'Not sent, replaced by a later change,',
    canceled: 'Not sent, canceled,',
    failed: 'Not confirmed by Google, asked',
    expired: 'Closed when the review expired here',
    removed: 'Closed when Google removed the review',
}
