import { createAsyncThunk, createSlice } from '@reduxjs/toolkit';
import { __, sprintf } from '@wordpress/i18n';
import { API, namespace, handleSliceError, notify } from '@GOSUtils/helper';

export const getItems = createAsyncThunk( 'gemoffload/getItems', async ( params, thunkAPI ) => {
	try {
		const res = await API.get( `${ namespace }items`, { params } );
		return res.data;
	} catch ( error ) {
		return handleSliceError( thunkAPI, error );
	}
} );

export const retryItems = createAsyncThunk( 'gemoffload/retryItems', async ( body, thunkAPI ) => {
	try {
		const res = await API.post( `${ namespace }items/retry`, body );
		notify(
			thunkAPI.dispatch,
			body.all
				? __( 'Every failed upload is queued again.', 'gemoffload' )
				/* translators: %d: number of files */
				: sprintf( __( '%d files queued again.', 'gemoffload' ), res.data.queued )
		);
		return res.data;
	} catch ( error ) {
		return handleSliceError( thunkAPI, error );
	}
} );

const itemsSlice = createSlice( {
	name: 'items',
	initialState: {
		data: [],
		total: 0,
		sources: [],
		exportUrl: '',
		loading: false,
	},
	reducers: {},
	extraReducers: ( builder ) => {
		builder
			.addCase( getItems.pending, ( state ) => {
				state.loading = true;
			} )
			.addCase( getItems.fulfilled, ( state, action ) => {
				state.loading = false;
				state.data = action.payload.items;
				state.total = action.payload.total;
				state.sources = action.payload.sources || [];
				state.exportUrl = action.payload.export_url || '';
			} )
			.addCase( getItems.rejected, ( state ) => {
				state.loading = false;
			} );
	},
} );

export default itemsSlice.reducer;
